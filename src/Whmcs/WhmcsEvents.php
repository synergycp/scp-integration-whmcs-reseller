<?php

namespace Scp\WhmcsReseller\Whmcs;

use Scp\Server;
use Scp\WhmcsReseller\Client\ClientService;
use Scp\WhmcsReseller\Database\Database;
use Scp\WhmcsReseller\LogFactory;
use Scp\WhmcsReseller\Server\ServerService;
use Scp\WhmcsReseller\Server\Usage\UsageUpdater;
use Scp\WhmcsReseller\Ticket\TicketCreationFailed;
use Scp\WhmcsReseller\Ticket\TicketManager;

/**
 * Class Responsibilities:
 *  - Respond to internal WHMCS events by routing them into proper handlers.
 */
class WhmcsEvents
{
    // The internal WHMCS names of events.
    // TODO: move to interface

    /**
     * @var string
     */
    const PROVISION = 'CreateAccount';

    /**
     * @var string
     */
    const TERMINATE = 'TerminateAccount';

    /**
     * @var string
     */
    const SUSPEND = 'SuspendAccount';

    /**
     * @var string
     */
    const UNSUSPEND = 'UnsuspendAccount';

    /**
     * @var string
     */
    const USAGE = 'UsageUpdate';

    /**
     * @var string
     */
    const SUCCESS = 'success';

    /**
     * @var LogFactory`
     */
    protected $log;

    /**
     * @var UsageUpdater
     */
    protected $usage;

    /**
     * @var ServerService
     */
    protected $server;

    /**
     * @var WhmcsConfig
     */
    protected $config;

    /**
     * @var TicketManager
     */
    protected $ticket;

    /**
     * @var Database
     */
    protected $database;

    /**
     * @var ClientService
     */
    protected $clients;

    /**
     * @var WhmcsButtons
     */
    protected $buttons;

    /**
     * @param Database      $database
     * @param LogFactory    $log
     * @param WhmcsConfig   $config
     * @param UsageUpdater  $usage
     * @param ClientService $clients
     * @param ServerService $server
     * @param TicketManager $ticket
     * @param WhmcsButtons $buttons
     */
    public function __construct(
        Database $database,
        LogFactory $log,
        WhmcsConfig $config,
        UsageUpdater $usage,
        ClientService $clients,
        ServerService $server,
        TicketManager $ticket,
        WhmcsButtons $buttons
    ) {
        $this->log = $log;
        $this->usage = $usage;
        $this->config = $config;
        $this->server = $server;
        $this->ticket = $ticket;
        $this->clients = $clients;
        $this->database = $database;
        $this->buttons = $buttons;
    }

    /**
     * @return array
     */
    public static function functions()
    {
        return [
            static::PROVISION => 'provision',
            static::USAGE => 'usage',
            static::TERMINATE => 'terminate',
            static::SUSPEND => 'suspend',
            static::UNSUSPEND => 'unsuspend',
        ];
    }

    /**
     * Triggered on Server Provisioning.
     *
     * @return string
     */
    public function provision()
    {
        try {
            $client = $this->clients->getOrCreate();
            $server = $this->server->currentOrFail();

            $server->grantAccess($client);

            $this->buttons->fillData();
        } catch (\Exception $exc) {
            return $exc->getMessage();
        }

        return static::SUCCESS;
    }

    /**
     * Run the usage update function.
     *
     * @return string
     */
    public function usage()
    {
        return $this->usage->runAndLogErrors()
            ? static::SUCCESS
            : 'Error running usage update';
    }

    /**
     * Terminate an account: remove the customer's access to the server.
     *
     * The server itself is left alone. It belongs to the reseller, who decides
     * separately whether to wipe or return it.
     *
     * @return string
     */
    public function terminate()
    {
        try {
            $this->removeCustomerAccess();
        } catch (\Exception $exc) {
            $this->logException($exc, __FUNCTION__);

            return $exc->getMessage();
        }

        return static::SUCCESS;
    }

    /**
     * Remove the access this module granted to the WHMCS customer on the
     * service's server. The reseller's own access is never touched.
     *
     * @throws \RuntimeException when the customer's access cannot be identified
     *                           but other sub-clients still have access.
     */
    protected function removeCustomerAccess()
    {
        if (!$this->server->currentId()) {
            // The service was never linked to a server.
            return;
        }

        $server = $this->server->currentOrFail();
        $email = $this->customerEmail();
        $mine = [];
        $others = 0;

        // Collect first: deleting while paging through the list skips entries.
        $accesses = $server->accesses()->where('is_primary', false)->all();
        foreach ($accesses as $access) {
            $client = $access->client;
            $accessEmail = $client && isset($client->email) ? $client->email : '';

            if ($email !== '' && strtolower(trim((string) $accessEmail)) === $email) {
                $mine[] = $access;
            } else {
                $others++;
            }
        }

        foreach ($mine as $access) {
            $access->delete();
        }

        if (!$mine && $others) {
            throw new \RuntimeException(sprintf(
                'No SynergyCP access for %s was found on server %s, but %d other account(s) still have access. Remove the access in SynergyCP.',
                $email !== '' ? $email : 'this customer',
                $server->id,
                $others
            ));
        }
    }

    /**
     * @return string the WHMCS customer's email, lower-cased.
     */
    private function customerEmail()
    {
        $details = $this->config->get('clientsdetails');
        $email = is_array($details) && isset($details['email']) ? $details['email'] : '';

        return strtolower(trim((string) $email));
    }

    /**
     * @param \Exception $exc
     * @param string     $action
     */
    private function logException(\Exception $exc, $action)
    {
        $this->log->activity(
            'SynergyCP: error during %s: %s',
            $action,
            $exc->getMessage()
        );
    }

    /**
     * Triggered on a Suspension event.
     *
     * @return string
     */
    public function suspend()
    {
        try {
            $server = $this->server->currentOrFail();

            try {
                // TODO: differentiate between auto and regular suspend.
                // TODO: get suspension reason
                $server->autoSuspendSubClients("See WHMCS");
                $this->createSuspensionTicket();

                return static::SUCCESS;
            } catch (Server\Exceptions\AutoSuspendIgnored $exc) {
                $this->createVipSuspensionTicket($server);
            }
        } catch (\Exception $exc) {
            $this->logException($exc, __FUNCTION__);

            return $exc->getMessage();
        }

        return static::SUCCESS;
    }

    /**
     * Run the create cancellation ticket delete action.
     *
     * @throws TicketCreationFailed
     */
    protected function createSuspensionTicket()
    {
        $message = sprintf(
            'Server with billing ID %d has been suspended.',
            $this->server->currentBillingId()
        );

        $this->ticket->create([
            'clientid' => $this->config->get('userid'),
            'subject' => 'Server Suspension',
            'message' => $message,
        ]);
    }

    /**
     * Run the create cancellation ticket delete action.
     *
     * @throws TicketCreationFailed
     */
    protected function createVipSuspensionTicket()
    {
        $message = sprintf(
            'This is a notice that the server with billing ID %d is pending suspension. We will not suspend any services on your account automatically, so this ticket will be manually reviewed before processing.',
            $this->server->currentBillingId()
        );

        $this->ticket->create([
            'clientid' => $this->config->get('userid'),
            'subject' => 'Pending Server Suspension',
            'message' => $message,
        ]);
    }

    /**
     * Triggered on an Unsuspension event.
     *
     * @return string
     */
    public function unsuspend()
    {
        try {
            $this->server
             	->currentOrFail()
             	->unsuspendSubClients();

            // return static::SUCCESS;
        } catch (\Exception $exc) {
            $this->logException($exc, __FUNCTION__);

            return $exc->getMessage();
        }

        return static::SUCCESS;
    }
}
