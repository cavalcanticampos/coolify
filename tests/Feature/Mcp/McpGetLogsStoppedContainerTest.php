<?php

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    config([
        'cache.default' => 'array',
        'session.driver' => 'array',
        'queue.default' => 'sync',
        'app.maintenance.store' => 'array',
        'constants.ssh.mux_enabled' => false,
    ]);
    $settings = new InstanceSettings(['is_mcp_server_enabled' => true]);
    $settings->id = 0;
    $settings->save();

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    session(['currentTeam' => $this->team]);

    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $server->settings->update(['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    $environment = Project::factory()->create(['team_id' => $this->team->id])->environments()->first();
    $this->destinationAttributes = ['destination_id' => $destination->id, 'destination_type' => $destination->getMorphClass()];
    $this->environmentId = $environment->id;
    $this->serverId = $server->id;

    $this->application = Application::factory()->create([
        'environment_id' => $environment->id,
        'status' => 'restarting:unknown',
        'container_present' => true,
        ...$this->destinationAttributes,
    ]);
});

/**
 * @param  list<array<string, string>>  $containers  `docker ps -a` rows
 */
function fakeMcpDockerContainers(array $containers): void
{
    Process::fake(function ($process) use ($containers) {
        $script = remoteProcessScript($process);

        return match (true) {
            str_contains($script, 'docker ps') => Process::result(output: collect($containers)->map(fn ($row) => json_encode($row))->implode(PHP_EOL)),
            str_contains($script, 'docker inspect') => $containers === []
                ? Process::result(errorOutput: 'Error: No such object', exitCode: 1)
                : Process::result(output: json_encode(['State' => ['Status' => $containers[0]['State']]])),
            str_contains($script, 'docker logs') => Process::result(output: str_contains($script, 'running-id') ? 'running container output' : 'crash output'),
            default => Process::result(),
        };
    });
}

/**
 * @return array<string, mixed>
 */
function mcpGetLogs(string $resource, string $uuid): array
{
    auth()->forgetGuards();
    $token = test()->user->createToken('mcp-get-logs', ['read', 'read:sensitive'])->plainTextToken;

    $response = test()->withToken($token)->withHeaders(['Accept' => 'application/json, text/event-stream'])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'get_logs', 'arguments' => (object) ['resource' => $resource, 'uuid' => $uuid]],
    ])->assertOk();

    return json_decode($response->json('result.content.0.text'), true)['data'];
}

it('returns the logs of a crash-looping or exited application container', function (string $status, string $state) {
    $this->application->update(['status' => $status]);
    fakeMcpDockerContainers([['ID' => 'stopped-id', 'Names' => 'app', 'Labels' => '', 'State' => $state]]);

    $data = mcpGetLogs('application', $this->application->uuid);

    expect($data['ok'])->toBeTrue()
        ->and($data['logs'])->toBe('crash output');
})->with([
    'restarting' => ['restarting:unknown', 'restarting'],
    'exited' => ['exited', 'exited'],
]);

it('prefers the running application container over a stopped one', function () {
    fakeMcpDockerContainers([
        ['ID' => 'stopped-id', 'Names' => 'old', 'Labels' => '', 'State' => 'exited'],
        ['ID' => 'running-id', 'Names' => 'new', 'Labels' => '', 'State' => 'running'],
    ]);

    expect(mcpGetLogs('application', $this->application->uuid)['logs'])->toBe('running container output');
});

it('still reports not_running without checking the server when the application container is gone', function () {
    $this->application->update(['status' => 'exited', 'container_present' => false]);
    Process::fake();

    expect(mcpGetLogs('application', $this->application->uuid)['reason'])->toBe('not_running');
    Process::assertNothingRan();
});

it('returns the logs of a crash-looping or exited database container', function (string $status, string $state) {
    $database = StandalonePostgresql::query()->create([
        'name' => 'stopped-database',
        'environment_id' => $this->environmentId,
        'postgres_password' => 'secret',
        'status' => $status,
        ...$this->destinationAttributes,
    ]);
    fakeMcpDockerContainers([['ID' => 'stopped-id', 'Names' => $database->uuid, 'State' => $state]]);

    $data = mcpGetLogs('database', $database->uuid);

    expect($data['ok'])->toBeTrue()
        ->and($data['logs'])->toBe('crash output');
})->with([
    'restarting' => ['restarting:unhealthy', 'restarting'],
    'exited' => ['exited:unhealthy', 'exited'],
]);

it('returns the logs of a crash-looping or exited service container', function (string $status, string $state) {
    $service = Service::factory()->create([
        'environment_id' => $this->environmentId,
        'server_id' => $this->serverId,
        ...$this->destinationAttributes,
    ]);
    $child = ServiceApplication::create(['name' => 'web', 'service_id' => $service->id, 'status' => $status]);
    fakeMcpDockerContainers([['ID' => 'stopped-id', 'Names' => "web-{$service->uuid}", 'State' => $state]]);

    expect(mcpGetLogs('service', $service->uuid))->toMatchArray(['ok' => true, 'logs' => 'crash output'])
        ->and(mcpGetLogs('service_application', $child->uuid))->toMatchArray(['ok' => true, 'logs' => 'crash output']);
})->with([
    'restarting' => ['restarting:unhealthy', 'restarting'],
    'exited' => ['exited:unhealthy', 'exited'],
]);

it('fails without reading logs when the container no longer exists', function () {
    $database = StandalonePostgresql::query()->create([
        'name' => 'removed-database',
        'environment_id' => $this->environmentId,
        'postgres_password' => 'secret',
        'status' => 'restarting:unhealthy',
        ...$this->destinationAttributes,
    ]);
    fakeMcpDockerContainers([]);

    $data = mcpGetLogs('database', $database->uuid);

    expect($data['reason'])->toBe('log_fetch_failed')
        ->and($data['message'])->toBe('Database container does not exist.');
    Process::assertDidntRun(fn ($process) => str_contains(remoteProcessScript($process), 'docker logs'));
});
