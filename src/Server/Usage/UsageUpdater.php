<?php

namespace Scp\WhmcsReseller\Server\Usage;

use Scp\Server\Server;
use Scp\Server\ServerRepository;
use Scp\WhmcsReseller\Database\Database;
use Scp\WhmcsReseller\LogFactory;

/**
 * Syncs bandwidth usage and server state from SynergyCP into WHMCS.
 *
 * A WHMCS service is linked to a server by its "SynergyCP Server ID" custom
 * field, so that field is the only thing used to decide which service a
 * server's usage belongs to.
 *
 * To exercise this manually, run the WHMCS cron task from the WHMCS root:
 *   php crons/cron.php do --UpdateServerUsage -vvv
 */
class UsageUpdater {
  /**
   * The module name WHMCS stores on a product (tblproducts.servertype).
   */
  const MODULE = 'synergycpreseller';

  /**
   * Name of the product custom field holding the SynergyCP server ID.
   */
  const SERVER_ID_FIELD = 'SynergyCP Server ID';

  /**
   * @var LogFactory
   */
  private $log;

  /**
   * @var UsageFormatter
   */
  private $format;

  /**
   * @var ServerRepository
   */
  private $servers;

  /**
   * @var Database
   */
  private $database;

  public function __construct(
    Database $database, LogFactory $log, UsageFormatter $format, ServerRepository $servers
  ) {
    $this->log = $log;
    $this->format = $format;
    $this->servers = $servers;
    $this->database = $database;
  }

  /**
   * @return bool
   */
  public function runAndLogErrors() {
    try {
      return $this->run();
    } catch (\Exception $exc) {
      $this->log->activity(
        'SynergyCP: Error running usage update: %s',
        $exc->getMessage()
      );
    }

    return false;
  }

  /**
   * @return bool
   */
  public function run() {
    $fail = $this->syncBandwidthUsage();

    $this->log->activity('SynergyCP: Completed usage update');

    return !$fail;
  }

  private function syncBandwidthUsage() {
    $fail = false;
    $services = $this->serviceIdsByServerId();

    if (!$services) {
      return $fail;
    }

    $this->servers->query()->chunk(
      100,
      function ($servers) use (&$fail, $services) {
        foreach ($servers as $server) {
          $serverId = (string) $server->id;
          if (!isset($services[$serverId])) {
            // Not sold through this WHMCS.
            continue;
          }
          try {
            $this->updateServices($services[$serverId], $server);
          } catch (\Exception $exc) {
            $this->log->activity(
              'SynergyCP: Usage Update failed: %s',
              $exc->getMessage()
            );
            $fail = true;
          }
        }
      }
    );

    return $fail;
  }

  /**
   * Live services on this module's products, grouped by the server they are
   * linked to.
   *
   * @return array WHMCS service IDs keyed by SynergyCP server ID.
   */
  private function serviceIdsByServerId() {
    $rows = $this->database
      ->table('tblhosting')
      ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
      ->join('tblcustomfields', 'tblcustomfields.relid', '=', 'tblproducts.id')
      ->join('tblcustomfieldsvalues', 'tblcustomfieldsvalues.fieldid', '=', 'tblcustomfields.id')
      ->whereRaw('tblcustomfieldsvalues.relid = tblhosting.id')
      ->where('tblproducts.servertype', self::MODULE)
      ->where('tblcustomfields.type', 'product')
      ->where(function ($query) {
        // WHMCS allows "Field Name|Display Name" as a custom field name.
        $query
          ->where('tblcustomfields.fieldname', self::SERVER_ID_FIELD)
          ->orWhere('tblcustomfields.fieldname', 'like', self::SERVER_ID_FIELD . '|%');
      })
      ->whereNotIn('tblhosting.domainstatus', ['Terminated'])
      ->get(['tblhosting.id as service_id', 'tblcustomfieldsvalues.value as server_id']);

    $services = [];
    foreach ($rows as $row) {
      $serverId = trim((string) $row->server_id);
      if ($serverId !== '') {
        $services[$serverId][] = $row->service_id;
      }
    }

    return $services;
  }

  /**
   * Write bandwidth usage for any live service, but only toggle the status of
   * services WHMCS already considers Active or Suspended. Pending, Cancelled,
   * Fraud and similar statuses are owned by WHMCS and left untouched.
   *
   * @param int[]  $serviceIds
   * @param Server $server
   */
  private function updateServices(array $serviceIds, Server $server) {
    $this->database
      ->table('tblhosting')
      ->whereIn('id', $serviceIds)
      ->whereNotIn('domainstatus', ['Terminated'])
      ->update($this->prepareUsageUpdates($server));

    $this->database
      ->table('tblhosting')
      ->whereIn('id', $serviceIds)
      ->whereIn('domainstatus', ['Active', 'Suspended'])
      ->update(['domainstatus' => $this->statusFor($server)]);
  }

  /**
   * @param Server $server
   *
   * @return array
   */
  private function prepareUsageUpdates(Server $server) {
    $usage = $server->usage;

    return [
      'bwusage' => $usage ? $this->format->bitsToMB($usage->used, 3) : 0,
      'bwlimit' => $usage ? $this->format->bitsToMB($usage->max, 3) : 0,
    ];
  }

  /**
   * @param Server $server
   *
   * @return string
   */
  private function statusFor(Server $server) {
    $access = $server->access;

    return $access && $access->is_active ? 'Active' : 'Suspended';
  }
}
