<?php

use Scp\Api\ApiQuery;
use Scp\Server\Access;
use Scp\Server\Server;
use Scp\Support\Collection;
use Scp\WhmcsReseller\Client\ClientService;
use Scp\WhmcsReseller\Database\Database;
use Scp\WhmcsReseller\LogFactory;
use Scp\WhmcsReseller\Server\ServerService;
use Scp\WhmcsReseller\Server\Usage\UsageUpdater;
use Scp\WhmcsReseller\Ticket\TicketManager;
use Scp\WhmcsReseller\Whmcs\WhmcsButtons;
use Scp\WhmcsReseller\Whmcs\WhmcsConfig;
use Scp\WhmcsReseller\Whmcs\WhmcsEvents;

class WhmcsEventsTest extends TestCase
{
    public function setUp(): void
    {
        $this->events = new WhmcsEvents(
            Mockery::mock(Database::class),
            $this->log = Mockery::mock(LogFactory::class),
            $this->config = Mockery::mock(WhmcsConfig::class),
            Mockery::mock(UsageUpdater::class),
            Mockery::mock(ClientService::class),
            $this->server = Mockery::mock(ServerService::class),
            Mockery::mock(TicketManager::class),
            Mockery::mock(WhmcsButtons::class)
        );
        $this->config
            ->shouldReceive('get')
            ->with('clientsdetails')
            ->andReturn(['email' => 'Customer@Example.com '])
            ->byDefault();
    }

    public function testTerminateRemovesOnlyTheCustomersAccess()
    {
        $mine = $this->access('customer@example.com');
        $other = $this->access('someone-else@example.com');
        $mine->shouldReceive('delete')->once();
        $other->shouldNotReceive('delete');
        $this->linkedServer([$mine, $other]);

        $this->assertSame('success', $this->events->terminate());
    }

    public function testTerminateSucceedsWhenNobodyElseHasAccess()
    {
        $this->linkedServer([]);

        $this->assertSame('success', $this->events->terminate());
    }

    public function testTerminateSucceedsWhenTheServiceWasNeverLinked()
    {
        $this->server->shouldReceive('currentId')->andReturn('');
        $this->server->shouldNotReceive('currentOrFail');

        $this->assertSame('success', $this->events->terminate());
    }

    public function testTerminateReportsAccessItCannotAttributeToTheCustomer()
    {
        $other = $this->access('someone-else@example.com');
        $other->shouldNotReceive('delete');
        $this->linkedServer([$other]);
        $this->log->shouldReceive('activity')->once();

        $result = $this->events->terminate();

        $this->assertStringContainsString('customer@example.com', $result);
        $this->assertStringContainsString('server 700', $result);
        $this->assertStringContainsString('1 other account(s)', $result);
    }

    public function testTerminateReportsApiErrors()
    {
        $this->server->shouldReceive('currentId')->andReturn('700');
        $this->server->shouldReceive('currentOrFail')->andThrow(new \RuntimeException('Server not found'));
        $this->log
            ->shouldReceive('activity')
            ->once()
            ->with('SynergyCP: error during %s: %s', 'terminate', 'Server not found');

        $this->assertSame('Server not found', $this->events->terminate());
    }

    private function access($email)
    {
        $client = new stdClass();
        $client->email = $email;
        $access = Mockery::mock(Access::class);
        $access->shouldReceive('getAttribute')->with('client')->andReturn($client);

        return $access;
    }

    private function linkedServer(array $accesses)
    {
        $query = Mockery::mock(ApiQuery::class);
        // Only access the reseller granted to others; never the reseller's own.
        $query->shouldReceive('where')->once()->with('is_primary', false)->andReturnSelf();
        $query->shouldReceive('all')->once()->andReturn(new Collection($accesses));

        $server = Mockery::mock(Server::class);
        $server->shouldReceive('accesses')->once()->andReturn($query);
        $server->shouldReceive('getAttribute')->with('id')->andReturn(700);

        $this->server->shouldReceive('currentId')->andReturn('700');
        $this->server->shouldReceive('currentOrFail')->andReturn($server);
    }
}
