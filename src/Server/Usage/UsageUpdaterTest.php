<?php

namespace Scp\WhmcsReseller\Server\Usage;

use Illuminate\Database\Capsule\Manager as Capsule;
use Mockery;
use Scp\Api\ApiQuery;
use Scp\Server\Server;
use Scp\Server\ServerRepository;
use Scp\Support\Collection;
use Scp\WhmcsReseller\Database\Database;
use Scp\WhmcsReseller\LogFactory;
use stdClass;

/**
 * Runs the updater against a real (in-memory) database shaped like the WHMCS
 * tables it reads and writes, so the service lookup is tested as SQL.
 */
class UsageUpdaterTest
    extends \TestCase
{
    const RESELLER_PRODUCT = 5;
    const OTHER_PRODUCT = 6;
    const SERVER_ID_FIELD = 50;

    public function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();

        $schema = Capsule::schema();
        $schema->create('tblproducts', function ($table) {
            $table->integer('id');
            $table->string('servertype');
        });
        $schema->create('tblhosting', function ($table) {
            $table->integer('id');
            $table->integer('packageid');
            $table->string('domainstatus');
            $table->integer('bwusage')->default(0);
            $table->integer('bwlimit')->default(0);
        });
        $schema->create('tblcustomfields', function ($table) {
            $table->integer('id');
            $table->string('type');
            $table->integer('relid');
            $table->string('fieldname');
        });
        $schema->create('tblcustomfieldsvalues', function ($table) {
            $table->integer('fieldid');
            $table->integer('relid');
            $table->string('value');
        });

        Capsule::table('tblproducts')->insert([
            ['id' => self::RESELLER_PRODUCT, 'servertype' => 'synergycpreseller'],
            ['id' => self::OTHER_PRODUCT, 'servertype' => 'cpanel'],
        ]);
        Capsule::table('tblcustomfields')->insert([
            [
                'id' => self::SERVER_ID_FIELD,
                'type' => 'product',
                'relid' => self::RESELLER_PRODUCT,
                'fieldname' => 'SynergyCP Server ID',
            ],
            // A different field on the same product must not be read as the server ID.
            ['id' => 51, 'type' => 'product', 'relid' => self::RESELLER_PRODUCT, 'fieldname' => 'Notes'],
            // A field with the right name on another module's product.
            ['id' => 52, 'type' => 'product', 'relid' => self::OTHER_PRODUCT, 'fieldname' => 'SynergyCP Server ID'],
            // A client custom field whose relid happens to equal the product ID.
            ['id' => 53, 'type' => 'client', 'relid' => self::RESELLER_PRODUCT, 'fieldname' => 'SynergyCP Server ID'],
        ]);

        $this->updater = new UsageUpdater(
            new Database(),
            $this->log = Mockery::mock(LogFactory::class),
            $this->format = Mockery::mock(UsageFormatter::class),
            $this->servers = Mockery::mock(ServerRepository::class)
        );
        $this->format->shouldReceive('bitsToMB')->with(600000, 3)->andReturn(1000);
        $this->format->shouldReceive('bitsToMB')->with(5000000, 3)->andReturn(800);
    }

    public function testUsageGoesToTheServiceLinkedByServerId()
    {
        // The server's billing ID (2) is the hosting provider's number. Service 2
        // in this WHMCS is an unrelated product and must not be touched.
        $this->service(2, self::OTHER_PRODUCT, 'Active');
        $this->service(40, self::RESELLER_PRODUCT, 'Active', 700);
        $this->serversReturned([$this->server(700, 2, false)]);
        $this->expectCompleted();

        $this->assertTrue($this->updater->run());

        $this->assertService(40, 'Suspended', 1000, 800);
        $this->assertService(2, 'Active', 0, 0);
    }

    public function testSuspendedServiceIsReactivated()
    {
        $this->service(40, self::RESELLER_PRODUCT, 'Suspended', 700);
        $this->serversReturned([$this->server(700, null, true)]);
        $this->expectCompleted();

        $this->updater->run();

        $this->assertService(40, 'Active', 1000, 800);
    }

    public function testStatusIsOnlyChangedForActiveOrSuspendedServices()
    {
        $this->service(41, self::RESELLER_PRODUCT, 'Pending', 701);
        $this->service(42, self::RESELLER_PRODUCT, 'Cancelled', 702);
        $this->service(43, self::RESELLER_PRODUCT, 'Terminated', 703);
        $this->serversReturned([
            $this->server(701, null, true),
            $this->server(702, null, false),
            $this->server(703, null, true),
        ]);
        $this->expectCompleted();

        $this->updater->run();

        $this->assertService(41, 'Pending', 1000, 800);
        $this->assertService(42, 'Cancelled', 1000, 800);
        $this->assertService(43, 'Terminated', 0, 0);
    }

    public function testServicesOnOtherProductsAndOtherFieldsAreIgnored()
    {
        // Same server ID stored against another module's product.
        $this->service(60, self::OTHER_PRODUCT, 'Active');
        $this->fieldValue(52, 60, '700');
        // Same number stored in a different field of a reseller service.
        $this->service(61, self::RESELLER_PRODUCT, 'Active');
        $this->fieldValue(51, 61, '700');
        // Client custom field value whose relid collides with a service ID.
        $this->service(62, self::RESELLER_PRODUCT, 'Active');
        $this->fieldValue(53, 62, '700');
        // A reseller service with no server ID filled in.
        $this->service(63, self::RESELLER_PRODUCT, 'Active', '');
        // A real link, so the server list is requested.
        $this->service(64, self::RESELLER_PRODUCT, 'Active', 999);

        $this->serversReturned([$this->server(700, 60, false), $this->server(0, null, false)]);
        $this->expectCompleted();

        $this->updater->run();

        foreach ([60, 61, 62, 63, 64] as $serviceId) {
            $this->assertService($serviceId, 'Active', 0, 0);
        }
    }

    public function testFieldNameWithDisplayNameAndPaddedValueStillMatch()
    {
        Capsule::table('tblcustomfields')
            ->where('id', self::SERVER_ID_FIELD)
            ->update(['fieldname' => 'SynergyCP Server ID|Server number']);
        $this->service(40, self::RESELLER_PRODUCT, 'Active', ' 700 ');
        $this->serversReturned([$this->server(700, null, false)]);
        $this->expectCompleted();

        $this->updater->run();

        $this->assertService(40, 'Suspended', 1000, 800);
    }

    public function testEveryLiveServiceLinkedToTheServerIsUpdated()
    {
        $this->service(40, self::RESELLER_PRODUCT, 'Cancelled', 700);
        $this->service(44, self::RESELLER_PRODUCT, 'Active', 700);
        $this->serversReturned([$this->server(700, null, false)]);
        $this->expectCompleted();

        $this->updater->run();

        $this->assertService(40, 'Cancelled', 1000, 800);
        $this->assertService(44, 'Suspended', 1000, 800);
    }

    public function testEachServiceOnlyFollowsItsOwnServer()
    {
        $this->service(45, self::RESELLER_PRODUCT, 'Active', 710);
        $this->service(46, self::RESELLER_PRODUCT, 'Active', 711);
        $this->serversReturned([
            $this->server(710, null, true),
            $this->server(711, null, false),
        ]);
        $this->expectCompleted();

        $this->updater->run();

        $this->assertService(45, 'Active', 1000, 800);
        $this->assertService(46, 'Suspended', 1000, 800);
    }

    public function testServerListIsNotRequestedWithoutLinkedServices()
    {
        $this->service(2, self::OTHER_PRODUCT, 'Active');
        $this->servers->shouldNotReceive('query');
        $this->expectCompleted();

        $this->assertTrue($this->updater->run());
    }

    public function testRunAndLogErrorsReportsAnyFailure()
    {
        $this->service(40, self::RESELLER_PRODUCT, 'Active', 700);
        $query = Mockery::mock(ApiQuery::class);
        $this->servers->shouldReceive('query')->once()->andReturn($query);
        $query->shouldReceive('chunk')->andThrow(new \RuntimeException('api unavailable'));
        $this->log
            ->shouldReceive('activity')
            ->once()
            ->with('SynergyCP: Error running usage update: %s', 'api unavailable')
        ;

        $this->assertFalse($this->updater->runAndLogErrors());
    }

    private function service($id, $productId, $status, $serverId = null)
    {
        Capsule::table('tblhosting')->insert([
            'id' => $id,
            'packageid' => $productId,
            'domainstatus' => $status,
        ]);

        if ($serverId !== null) {
            $this->fieldValue(self::SERVER_ID_FIELD, $id, (string) $serverId);
        }
    }

    private function fieldValue($fieldId, $serviceId, $value)
    {
        Capsule::table('tblcustomfieldsvalues')->insert([
            'fieldid' => $fieldId,
            'relid' => $serviceId,
            'value' => $value,
        ]);
    }

    private function server($id, $billingId, $isActive)
    {
        $billing = new stdClass();
        $billing->id = $billingId;
        $usage = new stdClass();
        $usage->used = 600 * 1000;
        $usage->max = 5000 * 1000;
        $access = new stdClass();
        $access->is_active = $isActive;

        $server = Mockery::mock(Server::class);
        $server->shouldReceive('getAttribute')->with('id')->andReturn($id);
        $server->shouldReceive('getAttribute')->with('billing')->andReturn($billing);
        $server->shouldReceive('getAttribute')->with('usage')->andReturn($usage);
        $server->shouldReceive('getAttribute')->with('access')->andReturn($access);

        return $server;
    }

    private function serversReturned(array $items)
    {
        $query = Mockery::mock(ApiQuery::class);
        // The list must be requested as is: no filter names the API ignores.
        $query->shouldNotReceive('where');
        $query
            ->shouldReceive('chunk')
            ->once()
            ->andReturnUsing(function ($_, $callback) use ($items) {
                $callback(new Collection($items));
            })
        ;
        $this->servers->shouldReceive('query')->once()->andReturn($query);
    }

    private function expectCompleted()
    {
        $this->log->shouldReceive('activity')->once()->with('SynergyCP: Completed usage update');
    }

    private function assertService($id, $status, $bwusage, $bwlimit)
    {
        $service = Capsule::table('tblhosting')->where('id', $id)->first();

        $this->assertSame(
            [$status, $bwusage, $bwlimit],
            [$service->domainstatus, (int) $service->bwusage, (int) $service->bwlimit],
            "Service $id"
        );
    }
}
