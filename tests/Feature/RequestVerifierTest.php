<?php

use Firith\Converse\GoogleChat\Tests\Support\GoogleChat;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\Jobs\HandleInboundEvent;

function postGoogleChatEvent(string $token, array $payload = []): TestResponse
{
    return test()->postJson(
        route('converse.webhook', ['bot' => 'assistant', 'connection' => 'google-chat']),
        $payload === [] ? GoogleChat::spaceMessage() : $payload,
        ['Authorization' => 'Bearer '.$token],
    );
}

it('acknowledges with an empty JSON object and queues the event once when the project number token is signed by Chat', function () {
    GoogleChat::configure();
    GoogleChat::fakeGoogle();
    Queue::fake([HandleInboundEvent::class]);

    postGoogleChatEvent(GoogleChat::token(GoogleChat::projectNumberClaims()))->assertOk()->assertContent('{}');

    Queue::assertPushed(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->bot() === 'assistant'
            && $job->chatConnection() === 'google-chat'
            && $job->payload()['message']['name'] === 'spaces/AAAA/messages/MMMM.MMMM',
    );
    Queue::assertPushedTimes(HandleInboundEvent::class, 1);
});

it('returns 404 when the request has no bearer token', function () {
    GoogleChat::configure();
    GoogleChat::fakeGoogle();
    Queue::fake([HandleInboundEvent::class]);

    $this->postJson(route('converse.webhook', ['bot' => 'assistant', 'connection' => 'google-chat']), GoogleChat::spaceMessage())
        ->assertNotFound();

    Queue::assertNotPushed(HandleInboundEvent::class);
});

it('returns 404 when the token is rejected', function (string $token) {
    GoogleChat::configure();
    GoogleChat::fakeGoogle();
    Queue::fake([HandleInboundEvent::class]);

    postGoogleChatEvent($token)->assertNotFound();

    Queue::assertNotPushed(HandleInboundEvent::class);
})->with([
    'signed by an unknown key' => fn (): string => GoogleChat::token(GoogleChat::projectNumberClaims(), key: 'attacker'),
    'with an unknown key id' => fn (): string => GoogleChat::token(GoogleChat::projectNumberClaims(), kid: 'unknown'),
    'for another project' => fn (): string => GoogleChat::token(GoogleChat::projectNumberClaims(['aud' => '999999999999'])),
    'from another issuer' => fn (): string => GoogleChat::token(GoogleChat::projectNumberClaims(['iss' => 'someone@example.iam.gserviceaccount.com'])),
    'that has expired' => fn (): string => GoogleChat::token(GoogleChat::projectNumberClaims(['exp' => time() - 120])),
    'that is malformed' => fn (): string => 'not-a-jwt',
]);

it('returns 404 when no audience is configured', function () {
    GoogleChat::configure(['audience' => null]);
    GoogleChat::fakeGoogle();
    Queue::fake([HandleInboundEvent::class]);

    postGoogleChatEvent(GoogleChat::token(GoogleChat::projectNumberClaims()))->assertNotFound();

    Queue::assertNotPushed(HandleInboundEvent::class);
});

it('accepts endpoint URL tokens from Chat and from the project add-on service agent', function (string $email) {
    GoogleChat::configure(['audience' => GoogleChat::ENDPOINT, 'project_number' => GoogleChat::PROJECT_NUMBER]);
    GoogleChat::fakeGoogle();
    Queue::fake([HandleInboundEvent::class]);

    postGoogleChatEvent(GoogleChat::token(GoogleChat::idTokenClaims($email)))->assertOk()->assertContent('{}');

    Queue::assertPushed(HandleInboundEvent::class);
})->with([
    'classic Chat app' => 'chat@system.gserviceaccount.com',
    'Workspace add-on' => 'service-'.GoogleChat::PROJECT_NUMBER.'@gcp-sa-gsuiteaddons.iam.gserviceaccount.com',
]);

it('returns 404 for endpoint URL tokens from another project add-on or an unverified email', function (array $claims) {
    GoogleChat::configure(['audience' => GoogleChat::ENDPOINT, 'project_number' => GoogleChat::PROJECT_NUMBER]);
    GoogleChat::fakeGoogle();
    Queue::fake([HandleInboundEvent::class]);

    postGoogleChatEvent(GoogleChat::token($claims))->assertNotFound();

    Queue::assertNotPushed(HandleInboundEvent::class);
})->with([
    'another project' => fn () => GoogleChat::idTokenClaims('service-999999999999@gcp-sa-gsuiteaddons.iam.gserviceaccount.com'),
    'unverified email' => fn () => GoogleChat::idTokenClaims('chat@system.gserviceaccount.com', ['email_verified' => false]),
    'another audience' => fn () => GoogleChat::idTokenClaims('chat@system.gserviceaccount.com', ['aud' => 'https://other.example/hook']),
]);
