<?php

use Firith\Converse\GoogleChat\Tests\Support\GoogleChat;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const KEY_QUESTION = 'Where is the service account JSON key?';
const PROJECT_QUESTION = 'What is the number of your Google Cloud project?';
const APP_TYPE_QUESTION = 'How is the Chat app built?';
const AUDIENCE_QUESTION = 'Which authentication audience should Google Chat use?';
const URL_QUESTION = 'What is the public URL of your application?';
const CHECK_QUESTION = 'Check the connection to Google Chat now?';

beforeEach(function () {
    $this->setupDirectory = sys_get_temp_dir().'/converse-google-chat-'.Str::random(8);

    File::ensureDirectoryExists($this->setupDirectory.'/storage');
    File::put($this->setupDirectory.'/.env', "APP_NAME=Lumina\nAPP_URL=https://lumina.example\n");
    File::put($this->setupDirectory.'/key.json', json_encode([...GoogleChat::credentials(), 'project_id' => 'lumina-chat']));

    app()->useEnvironmentPath($this->setupDirectory);
    app()->useStoragePath($this->setupDirectory.'/storage');

    GoogleChat::configure(['credentials' => null, 'audience' => null]);
});

afterEach(function () {
    File::deleteDirectory($this->setupDirectory);
});

function setupEnvironment(): string
{
    return File::get(test()->setupDirectory.'/.env');
}

it('configures a classic Chat app with a project number audience and verifies it with Google', function () {
    GoogleChat::fakeGoogle([
        'chat.googleapis.com/v1/spaces*' => Http::response(['spaces' => []]),
    ]);
    $copiedKey = $this->setupDirectory.'/storage/app/private/google-chat/assistant-service-account.json';

    $this->artisan('converse:setup', ['connection' => 'google-chat'])
        ->expectsQuestion(KEY_QUESTION, $this->setupDirectory.'/key.json')
        ->expectsConfirmation("Copy the key to [{$copiedKey}]?", 'yes')
        ->expectsQuestion(PROJECT_QUESTION, GoogleChat::PROJECT_NUMBER)
        ->expectsQuestion(APP_TYPE_QUESTION, 'classic')
        ->expectsQuestion(AUDIENCE_QUESTION, 'project')
        ->expectsQuestion(URL_QUESTION, 'https://lumina.example')
        ->expectsOutputToContain('https://lumina.example/converse/assistant/google-chat')
        ->expectsConfirmation(CHECK_QUESTION, 'yes')
        ->expectsOutputToContain('assistant is ready in Google Chat')
        ->assertSuccessful();

    expect(setupEnvironment())
        ->toContain("GOOGLE_CHAT_CREDENTIALS=\"{$copiedKey}\"")
        ->toContain('GOOGLE_CHAT_AUDIENCE='.GoogleChat::PROJECT_NUMBER)
        ->toContain('GOOGLE_CHAT_PROJECT_NUMBER='.GoogleChat::PROJECT_NUMBER)
        ->toContain('GOOGLE_CHAT_ADDON=false')
        ->and(File::get($copiedKey))->toBe(File::get($this->setupDirectory.'/key.json'))
        ->and(fileperms($copiedKey) & 0777)->toBe(0600);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://chat.googleapis.com/v1/spaces?pageSize=1'
        && $request->hasHeader('Authorization', 'Bearer ya29.test-token'));
});

it('configures a Workspace add-on with the endpoint URL audience and keeps the key in place', function () {
    GoogleChat::fakeGoogle();

    $this->artisan('converse:setup', ['connection' => 'google-chat'])
        ->expectsQuestion(KEY_QUESTION, $this->setupDirectory.'/key.json')
        ->expectsConfirmation('Copy the key to ['.$this->setupDirectory.'/storage/app/private/google-chat/assistant-service-account.json]?', 'no')
        ->expectsQuestion(PROJECT_QUESTION, GoogleChat::PROJECT_NUMBER)
        ->expectsQuestion(APP_TYPE_QUESTION, 'addon')
        ->expectsQuestion(URL_QUESTION, 'https://lumina.example')
        ->expectsConfirmation(CHECK_QUESTION, 'no')
        ->expectsOutputToContain('assistant is configured for Google Chat')
        ->assertSuccessful();

    expect(setupEnvironment())
        ->toContain('GOOGLE_CHAT_CREDENTIALS="'.realpath($this->setupDirectory.'/key.json').'"')
        ->toContain('GOOGLE_CHAT_AUDIENCE="https://lumina.example/converse/assistant/google-chat"')
        ->toContain('GOOGLE_CHAT_ADDON=true')
        ->not->toContain('AUDIENCE='.GoogleChat::PROJECT_NUMBER);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'chat.googleapis.com'));
});

it('stops with an error when the key file is missing or not a service account key', function (string $file, string $error) {
    GoogleChat::fakeGoogle();
    File::put($this->setupDirectory.'/user.json', json_encode(['type' => 'authorized_user']));

    $this->artisan('converse:setup', ['connection' => 'google-chat'])
        ->expectsQuestion(KEY_QUESTION, $this->setupDirectory.'/'.$file)
        ->expectsOutputToContain($error)
        ->assertFailed();

    expect(setupEnvironment())->not->toContain('GOOGLE_CHAT_');
})->with([
    'missing file' => ['missing.json', 'does not exist or is not readable'],
    'user credentials' => ['user.json', 'This file is not a service account JSON key.'],
]);

it('asks for the key again when Google rejects it', function () {
    GoogleChat::fakeGoogle([
        'https://oauth2.googleapis.com/token' => Http::sequence()
            ->push(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400)
            ->push(['access_token' => 'ya29.test-token', 'expires_in' => 3599]),
    ]);

    $this->artisan('converse:setup', ['connection' => 'google-chat'])
        ->expectsQuestion(KEY_QUESTION, $this->setupDirectory.'/key.json')
        ->expectsOutputToContain('Invalid JWT Signature.')
        ->expectsQuestion(KEY_QUESTION, $this->setupDirectory.'/key.json')
        ->expectsConfirmation('Copy the key to ['.$this->setupDirectory.'/storage/app/private/google-chat/assistant-service-account.json]?', 'no')
        ->expectsQuestion(PROJECT_QUESTION, GoogleChat::PROJECT_NUMBER)
        ->expectsQuestion(APP_TYPE_QUESTION, 'classic')
        ->expectsQuestion(AUDIENCE_QUESTION, 'project')
        ->expectsQuestion(URL_QUESTION, 'https://lumina.example')
        ->expectsConfirmation(CHECK_QUESTION, 'no')
        ->assertSuccessful();

    Http::assertSentCount(2);
});

it('keeps the configured service account and retries the Chat app check until Google accepts it', function () {
    GoogleChat::configure(['credentials' => $this->setupDirectory.'/key.json', 'audience' => GoogleChat::PROJECT_NUMBER]);
    GoogleChat::fakeGoogle([
        'chat.googleapis.com/v1/spaces*' => Http::sequence()
            ->push(['error' => ['code' => 404, 'message' => 'Google Chat app not found.']], 404)
            ->push(['spaces' => []]),
    ]);

    $this->artisan('converse:setup', ['connection' => 'google-chat'])
        ->expectsOutputToContain(GoogleChat::SERVICE_ACCOUNT.' is already configured.')
        ->expectsConfirmation('Continue setup with '.GoogleChat::SERVICE_ACCOUNT.'?', 'yes')
        ->expectsQuestion(PROJECT_QUESTION, GoogleChat::PROJECT_NUMBER)
        ->expectsQuestion(APP_TYPE_QUESTION, 'classic')
        ->expectsQuestion(AUDIENCE_QUESTION, 'project')
        ->expectsQuestion(URL_QUESTION, 'https://lumina.example')
        ->expectsConfirmation(CHECK_QUESTION, 'yes')
        ->expectsOutputToContain('Google Chat app not found.')
        ->expectsConfirmation('Check again?', 'yes')
        ->expectsOutputToContain('assistant is ready in Google Chat')
        ->assertSuccessful();

    expect(setupEnvironment())->not->toContain('GOOGLE_CHAT_CREDENTIALS');
});

it('rejects a project ID where the project number is expected', function () {
    GoogleChat::configure(['credentials' => $this->setupDirectory.'/key.json']);
    GoogleChat::fakeGoogle();

    $this->artisan('converse:setup', ['connection' => 'google-chat'])
        ->expectsConfirmation('Continue setup with '.GoogleChat::SERVICE_ACCOUNT.'?', 'yes')
        ->expectsQuestion(PROJECT_QUESTION, 'lumina-chat')
        ->expectsOutputToContain('The project number contains only digits.')
        ->assertFailed();

    expect(setupEnvironment())->not->toContain('GOOGLE_CHAT_');
});
