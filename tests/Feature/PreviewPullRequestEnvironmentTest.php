<?php

use App\Jobs\ApplicationDeploymentJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    $team = Team::factory()->create();
    $server = Server::factory()->create(['team_id' => $team->id]);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    $this->application = Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'build_pack' => 'dockerfile',
    ]);

});

it('renders configured pull request placeholders only for preview deployments', function (string $method, bool $legacyEscaping) {
    $application = $this->application;
    $application->environment_variables()->create([
        'key' => 'API_URL',
        'value' => 'https://{{pr_id}}.api.preview.example.com/{{pr_id}}',
        'is_buildtime' => true,
        'is_runtime' => true,
    ]);
    $preview = $application->environment_variables_preview()->where('key', 'API_URL')->firstOrFail();
    $preview->forceFill(['uses_legacy_escaping' => $legacyEscaping])->save();

    $reflection = new ReflectionClass(ApplicationDeploymentJob::class);
    $queue = Mockery::mock(ApplicationDeploymentQueue::class);
    $queue->shouldReceive('addLogEntry')->andReturnNull();

    foreach ([0, 42, 73] as $pullRequestId) {
        $job = $reflection->newInstanceWithoutConstructor();
        foreach ([
            'application' => $application->fresh(),
            'application_deployment_queue' => $queue,
            'build_pack' => 'dockerfile',
            'mainServer' => $application->destination->server,
            'pull_request_id' => $pullRequestId,
            'preview' => $pullRequestId ? new ApplicationPreview(['pull_request_id' => $pullRequestId]) : null,
            'commit' => 'HEAD',
            'container_name' => 'preview-env-app',
            'saved_outputs' => collect(),
        ] as $property => $value) {
            $reflection->getProperty($property)->setValue($job, $value);
        }

        $assignment = $reflection->getMethod($method)->invoke($job)->first(fn (string $line): bool => str_starts_with($line, 'API_URL='));
        $expected = $pullRequestId === 0 ? '{{pr_id}}' : (string) $pullRequestId;

        expect(trim(str($assignment)->after('=')->value(), "\"'"))->toBe("https://{$expected}.api.preview.example.com/{$expected}");
    }

    expect($preview->fresh()->value)->toBe('https://{{pr_id}}.api.preview.example.com/{{pr_id}}');
})->with([
    'runtime' => ['generate_runtime_environment_variables', false],
    'legacy runtime' => ['generate_runtime_environment_variables', true],
    'build time' => ['generate_buildtime_environment_variables', false],
]);

it('preserves ordinary braces and permits the exact token as a literal value', function (bool $literal, string $expectedTag) {
    $value = <<<'VALUE'
{"text":"{ } {{other}} {{ pr_id }}","template":"{{pr_id}}","dollar":"$NAME","slashes":"C:\\preview","quote":"it's"}
VALUE;

    $variable = $this->application->environment_variables_preview()->create([
        'key' => 'PAYLOAD',
        'value' => $value,
        'is_preview' => true,
        'is_literal' => $literal,
    ]);

    expect(json_decode($variable->getResolvedValueWithServer($this->application->destination->server, 42), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'text' => '{ } {{other}} {{ pr_id }}',
        'template' => $expectedTag,
        'dollar' => '$NAME',
        'slashes' => 'C:\\preview',
        'quote' => "it's",
    ])->and($variable->fresh()->value)->toBe($value);
})->with([
    'interpolated' => [false, '42'],
    'literal' => [true, '{{pr_id}}'],
]);

it('redacts the rendered preview value as well as the template from deployment logs', function () {
    $this->application->environment_variables_preview()->create([
        'key' => 'DATABASE_URL',
        'value' => 'postgres://example.local/database-{{pr_id}}',
        'is_preview' => true,
    ]);

    $queue = new ApplicationDeploymentQueue;
    $queue->pull_request_id = 42;
    $queue->setRelation('application', $this->application->fresh());

    expect($queue->redactLogText('connecting to postgres://example.local/database-42'))->not->toContain('database-42')
        ->and($queue->redactLogText('template postgres://example.local/database-{{pr_id}}'))->not->toContain('database-{{pr_id}}');
});
