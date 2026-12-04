<?php

use Firith\Converse\GoogleChat\GoogleChatDriver;
use Firith\Converse\GoogleChat\Tests\Support\GoogleChat;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

function googleChatDriver(array $config = []): GoogleChatDriver
{
    GoogleChat::configure($config);

    return Converse::connection('google-chat');
}

/**
 * @return array<int, mixed>
 */
function googleChatEvents(array $payload, array $config = []): array
{
    return iterator_to_array(googleChatDriver($config)->events($payload), false);
}

describe('inbound events', function () {
    it('turns a mention in a space into a threaded mention message', function () {
        [$message] = googleChatEvents(GoogleChat::spaceMessage());

        expect($message)->toBeInstanceOf(Message::class)
            ->and($message->text())->toBe('what is the status?')
            ->and($message->isMention())->toBeTrue()
            ->and($message->isDirectMessage())->toBeFalse()
            ->and($message->id())->toBe('spaces/AAAA/messages/MMMM.MMMM')
            ->and($message->eventId())->toBe('spaces/AAAA/messages/MMMM.MMMM')
            ->and($message->sentAt()->format(DATE_ATOM))->toBe('2026-12-03T10:15:30+00:00')
            ->and($message->thread()->connection())->toBe('google-chat')
            ->and($message->thread()->channel()->id())->toBe('spaces/AAAA')
            ->and($message->thread()->id())->toBe('spaces/AAAA/threads/TTTT')
            ->and($message->user()->id())->toBe('users/111222333')
            ->and($message->user()->name())->toBe('Jane Doe')
            ->and($message->user()->isBot())->toBeFalse();
    });

    it('keeps a whole direct message conversation in one thread', function () {
        [$message] = googleChatEvents(GoogleChat::directMessage('Szia!'));

        expect($message)->toBeInstanceOf(Message::class)
            ->and($message->text())->toBe('Szia!')
            ->and($message->isDirectMessage())->toBeTrue()
            ->and($message->isMention())->toBeFalse()
            ->and($message->thread()->channel()->id())->toBe('spaces/DDDD')
            ->and($message->thread()->id())->toBeNull();
    });

    it('turns a slash command into a command with its arguments', function () {
        $payload = GoogleChat::spaceMessage([
            'text' => '/deploy production now',
            'argumentText' => '/deploy production now',
            'slashCommand' => ['commandId' => '3'],
            'annotations' => [['type' => 'SLASH_COMMAND', 'slashCommand' => ['commandName' => '/deploy', 'commandId' => '3', 'type' => 'INVOKE']]],
        ]);

        [$command] = googleChatEvents($payload);

        expect($command)->toBeInstanceOf(Command::class)
            ->and($command->name())->toBe('deploy')
            ->and($command->text())->toBe('production now')
            ->and($command->thread()->id())->toBe('spaces/AAAA/threads/TTTT');
    });

    it('names an app command from the configured command map', function () {
        $payload = [
            'type' => 'APP_COMMAND',
            'eventTime' => '2026-12-03T10:15:30Z',
            'space' => ['name' => 'spaces/DDDD', 'spaceType' => 'DIRECT_MESSAGE'],
            'user' => GoogleChat::human(),
            'appCommandMetadata' => ['appCommandId' => 7, 'appCommandType' => 'QUICK_COMMAND'],
        ];

        [$command] = googleChatEvents($payload, ['commands' => [7 => 'help']]);

        expect($command)->toBeInstanceOf(Command::class)
            ->and($command->name())->toBe('help')
            ->and($command->text())->toBe('')
            ->and($command->isDirectMessage())->toBeTrue();
    });

    it('turns a card click into an action with its button value', function () {
        $payload = [
            'type' => 'CARD_CLICKED',
            'eventTime' => '2026-12-03T10:20:00Z',
            'space' => ['name' => 'spaces/AAAA', 'spaceType' => 'SPACE'],
            'user' => GoogleChat::human(),
            'message' => [
                'name' => 'spaces/AAAA/messages/BOT1.BOT1',
                'sender' => ['name' => 'users/app', 'type' => 'BOT'],
                'thread' => ['name' => 'spaces/AAAA/threads/TTTT'],
            ],
            'common' => [
                'invokedFunction' => 'approve',
                'parameters' => ['converse_action' => 'approve', 'converse_value' => 'token-123'],
            ],
        ];

        [$action] = googleChatEvents($payload);

        expect($action)->toBeInstanceOf(Action::class)
            ->and($action->actionId())->toBe('approve')
            ->and($action->value())->toBe('token-123')
            ->and($action->messageId())->toBe('spaces/AAAA/messages/BOT1.BOT1')
            ->and($action->user()->id())->toBe('users/111222333')
            ->and($action->thread()->id())->toBe('spaces/AAAA/threads/TTTT');
    });

    it('reads the chosen option of a menu from the form inputs', function () {
        $payload = [
            'type' => 'CARD_CLICKED',
            'space' => ['name' => 'spaces/AAAA', 'spaceType' => 'SPACE'],
            'user' => GoogleChat::human(),
            'message' => ['name' => 'spaces/AAAA/messages/BOT1.BOT1', 'thread' => ['name' => 'spaces/AAAA/threads/TTTT']],
            'common' => [
                'parameters' => ['converse_action' => 'environment'],
                'formInputs' => ['environment' => ['stringInputs' => ['value' => ['staging']]]],
            ],
        ];

        [$action] = googleChatEvents($payload);

        expect($action->actionId())->toBe('environment')
            ->and($action->value())->toBe('staging');
    });

    it('reads Google Workspace add-on message events', function () {
        $classic = GoogleChat::spaceMessage();
        $payload = [
            'commonEventObject' => ['hostApp' => 'CHAT'],
            'chat' => [
                'user' => GoogleChat::human(),
                'eventTime' => $classic['eventTime'],
                'messagePayload' => ['space' => $classic['space'], 'message' => $classic['message']],
            ],
        ];

        [$message] = googleChatEvents($payload);

        expect($message)->toBeInstanceOf(Message::class)
            ->and($message->text())->toBe('what is the status?')
            ->and($message->thread()->id())->toBe('spaces/AAAA/threads/TTTT');
    });

    it('reads Google Workspace add-on button clicks from the common parameters', function () {
        $payload = [
            'commonEventObject' => ['parameters' => ['converse_action' => 'retry', 'converse_value' => '42']],
            'chat' => [
                'user' => GoogleChat::human(),
                'buttonClickedPayload' => [
                    'space' => ['name' => 'spaces/DDDD', 'spaceType' => 'DIRECT_MESSAGE'],
                    'message' => ['name' => 'spaces/DDDD/messages/BOT2.BOT2'],
                ],
            ],
        ];

        [$action] = googleChatEvents($payload);

        expect($action)->toBeInstanceOf(Action::class)
            ->and($action->actionId())->toBe('retry')
            ->and($action->value())->toBe('42')
            ->and($action->isDirectMessage())->toBeTrue();
    });

    it('attaches uploaded files but skips Google Drive links', function () {
        [$message] = googleChatEvents(GoogleChat::spaceMessage(['attachment' => [
            [
                'name' => 'spaces/AAAA/messages/MMMM.MMMM/attachments/A1',
                'contentName' => 'report.pdf',
                'contentType' => 'application/pdf',
                'attachmentDataRef' => ['resourceName' => 'resource-abc'],
                'source' => 'UPLOADED_CONTENT',
            ],
            [
                'name' => 'spaces/AAAA/messages/MMMM.MMMM/attachments/A2',
                'contentName' => 'Plan',
                'contentType' => 'application/vnd.google-apps.document',
                'driveDataRef' => ['driveFileId' => 'drive-1'],
                'source' => 'DRIVE_FILE',
            ],
        ]]));

        expect($message->attachments())->toHaveCount(1)
            ->and($message->attachments()->first()->id())->toBe('resource-abc')
            ->and($message->attachments()->first()->name())->toBe('report.pdf')
            ->and($message->attachments()->first()->type())->toBe(AttachmentType::Document);
    });

    it('ignores events the bot cannot answer', function (array $payload) {
        expect(googleChatEvents($payload))->toBe([]);
    })->with([
        'removed from space' => [['type' => 'REMOVED_FROM_SPACE', 'space' => ['name' => 'spaces/AAAA']]],
        'added without a message' => [['type' => 'ADDED_TO_SPACE', 'space' => ['name' => 'spaces/AAAA']]],
        'unknown add-on payload' => [['chat' => ['user' => ['name' => 'users/1']]]],
    ]);
});

describe('outbound messages', function () {
    it('replies in the Chat thread with Markdown converted to Chat formatting', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA/messages*' => Http::response(['name' => 'spaces/AAAA/messages/R1.R1']),
        ]);
        $thread = new Thread('google-chat', 'spaces/AAAA', 'spaces/AAAA/threads/TTTT');

        $sent = googleChatDriver()->sendMessage($thread, Markdown::make("## Status\n\n**All good** and ~~broken~~ [docs](https://lumina.example/docs)\n\n```php\necho 1;\n```"));

        expect($sent->id())->toBe('spaces/AAAA/messages/R1.R1');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://chat.googleapis.com/v1/spaces/AAAA/messages?messageReplyOption=REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD'
            && $request->hasHeader('Authorization', 'Bearer ya29.test-token')
            && $request['thread'] === ['name' => 'spaces/AAAA/threads/TTTT']
            && $request['text'] === "*Status*\n\n*All good* and ~broken~ <https://lumina.example/docs|docs>\n\n```\necho 1;\n```");
    });

    it('signs one service account token and reuses it for later calls', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/DDDD/messages' => Http::response(['name' => 'spaces/DDDD/messages/R2.R2']),
        ]);
        $driver = googleChatDriver();
        $thread = new Thread('google-chat', 'spaces/DDDD', directMessage: true);

        $driver->sendMessage($thread, 'first');
        $driver->sendMessage($thread, 'second');

        Http::assertSentCount(3);
        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://oauth2.googleapis.com/token') {
                return false;
            }

            [$header, $claims] = array_map(
                fn (string $segment): array => json_decode(base64_decode(strtr($segment, '-_', '+/')), true),
                array_slice(explode('.', $request['assertion']), 0, 2),
            );

            return $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
                && $header['kid'] === 'service-account-key'
                && $claims['iss'] === GoogleChat::SERVICE_ACCOUNT
                && $claims['scope'] === 'https://www.googleapis.com/auth/chat.bot';
        });
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'spaces/DDDD/messages')
            && ! isset($request['thread'])
            && $request['text'] === 'second');
    });

    it('renders cards with buttons that carry their action and value', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA/messages*' => Http::response(['name' => 'spaces/AAAA/messages/C1.C1']),
        ]);

        googleChatDriver()->sendMessage(new Thread('google-chat', 'spaces/AAAA'), Card::make('Deploy')
            ->withSubtitle('production')
            ->add(Text::make('Ready to **ship** <v2>?'))
            ->add(Fields::make(Field::make('Branch', 'main')))
            ->add(Actions::make(
                Button::make('deploy')->withLabel('Deploy')->withValue('v2')->primary(),
                LinkButton::make('Open', 'https://lumina.example/deploys'),
                Select::make('environment')->withLabel('Environment')->option('Staging', 'staging'),
            )));

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'chat.googleapis.com')) {
                return false;
            }

            $card = $request['cardsV2'][0]['card'];
            $widgets = $card['sections'][0]['widgets'];

            return $card['header'] === ['title' => 'Deploy', 'subtitle' => 'production']
                && $widgets[0] === ['textParagraph' => ['text' => 'Ready to <b>ship</b> &lt;v2&gt;?']]
                && $widgets[1] === ['decoratedText' => ['topLabel' => 'Branch', 'text' => 'main', 'wrapText' => true]]
                && $widgets[2]['buttonList']['buttons'] === [
                    ['text' => 'Deploy', 'onClick' => ['action' => ['function' => 'deploy', 'parameters' => [
                        ['key' => 'converse_action', 'value' => 'deploy'],
                        ['key' => 'converse_value', 'value' => 'v2'],
                    ]]], 'type' => 'FILLED'],
                    ['text' => 'Open', 'onClick' => ['openLink' => ['url' => 'https://lumina.example/deploys']]],
                ]
                && $widgets[3]['selectionInput']['name'] === 'environment'
                && $widgets[3]['selectionInput']['items'] === [['text' => 'Staging', 'value' => 'staging', 'selected' => false]]
                && $request['fallbackText'] !== '';
        });
    });

    it('points add-on card actions at the endpoint URL', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA/messages*' => Http::response(['name' => 'spaces/AAAA/messages/C2.C2']),
        ]);

        googleChatDriver(['addon' => true, 'audience' => GoogleChat::ENDPOINT])->sendMessage(
            new Thread('google-chat', 'spaces/AAAA'),
            Card::make('Retry?')->add(Actions::make(Button::make('retry')->withLabel('Retry'))),
        );

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'chat.googleapis.com')
            && $request['cardsV2'][0]['card']['sections'][0]['widgets'][0]['buttonList']['buttons'][0]['onClick']['action']['function'] === GoogleChat::ENDPOINT);
    });

    it('sends ephemeral messages only the given user can see', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA/messages*' => Http::response(['name' => 'spaces/AAAA/messages/P1.P1']),
        ]);

        googleChatDriver()->sendEphemeralMessage(
            new Thread('google-chat', 'spaces/AAAA', 'spaces/AAAA/threads/TTTT'),
            'Only for you',
            new User('users/111222333'),
        );

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'chat.googleapis.com')
            && $request['privateMessageViewer'] === ['name' => 'users/111222333']
            && $request['text'] === 'Only for you');
    });

    it('replaces the text and cards of an edited message', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA/messages/R1.R1*' => Http::response(['name' => 'spaces/AAAA/messages/R1.R1']),
        ]);

        googleChatDriver()->editMessage(new Thread('google-chat', 'spaces/AAAA'), 'spaces/AAAA/messages/R1.R1', 'Updated');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === 'https://chat.googleapis.com/v1/spaces/AAAA/messages/R1.R1?updateMask=text%2Ccards_v2'
            && $request['text'] === 'Updated'
            && $request['cardsV2'] === []);
    });

    it('deletes messages', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA/messages/R1.R1' => Http::response([]),
        ]);

        googleChatDriver()->deleteMessage(new Thread('google-chat', 'spaces/AAAA'), 'spaces/AAAA/messages/R1.R1');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://chat.googleapis.com/v1/spaces/AAAA/messages/R1.R1');
    });

    it('finds the direct message space of a user', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces:findDirectMessage*' => Http::response(['name' => 'spaces/DDDD', 'spaceType' => 'DIRECT_MESSAGE']),
        ]);

        $thread = googleChatDriver()->openDirectMessage('111222333');

        expect($thread->channel()->id())->toBe('spaces/DDDD')
            ->and($thread->id())->toBeNull()
            ->and($thread->isDirectMessage())->toBeTrue();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://chat.googleapis.com/v1/spaces:findDirectMessage?name=users%2F111222333');
    });

    it('describes a space as a channel', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/spaces/AAAA' => Http::response([
                'name' => 'spaces/AAAA',
                'displayName' => 'Lumina',
                'spaceType' => 'SPACE',
                'membershipCount' => ['joinedDirectHumanUserCount' => 12],
            ]),
        ]);

        $channel = googleChatDriver()->getChannel('spaces/AAAA');

        expect($channel->name())->toBe('Lumina')
            ->and($channel->isDirectMessage())->toBeFalse()
            ->and($channel->memberCount())->toBe(12);
    });

    it('downloads uploaded attachments through the media endpoint', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/v1/media/*' => Http::response('%PDF-1.7'),
        ]);

        $contents = googleChatDriver()->downloadAttachment(
            new Attachment(AttachmentType::Document, 'application/pdf', 'report.pdf', id: 'resource-abc'),
            1024,
            10,
        );

        expect($contents)->toBe('%PDF-1.7');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://chat.googleapis.com/v1/media/resource-abc?alt=media'
            && $request->hasHeader('Authorization', 'Bearer ya29.test-token'));
    });

    it('throws a request exception with the Google error message when the API rejects a call', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'The caller does not have permission']], 403),
        ]);

        googleChatDriver()->sendMessage(new Thread('google-chat', 'spaces/AAAA'), 'Hello');
    })->throws(DriverRequestException::class, 'The caller does not have permission');

    it('throws a rate limit exception when Google answers 429 for longer than the turn may wait', function () {
        GoogleChat::fakeGoogle([
            'chat.googleapis.com/*' => Http::response(['error' => ['code' => 429, 'message' => 'Quota exceeded']], 429, ['Retry-After' => '30']),
        ]);

        googleChatDriver()->sendMessage(new Thread('google-chat', 'spaces/AAAA'), 'Hello');
    })->throws(RateLimitedException::class);
});

it('mentions users with the Chat user syntax and keys accounts by user resource name', function () {
    $driver = googleChatDriver();

    expect($driver->mention(new User('users/111222333'))->content())->toBe('<users/111222333>')
        ->and($driver->accountKey(new User('users/111222333')))->toBe('users/111222333')
        ->and($driver->accountKey(new User('users/app', isBot: true)))->toBeNull();
});

it('loads the service account key from a path relative to the application', function () {
    $relativePath = 'storage/app/private/google-chat-test-'.Str::random(8).'.json';
    File::ensureDirectoryExists(dirname(base_path($relativePath)));
    File::put(base_path($relativePath), json_encode(GoogleChat::credentials()));
    GoogleChat::fakeGoogle([
        'chat.googleapis.com/v1/spaces/AAAA/messages*' => Http::response(['name' => 'spaces/AAAA/messages/K1.K1']),
    ]);

    try {
        googleChatDriver(['credentials' => $relativePath])->sendMessage(new Thread('google-chat', 'spaces/AAAA'), 'Hello');
    } finally {
        File::delete(base_path($relativePath));
    }

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'chat.googleapis.com')
        && $request->hasHeader('Authorization', 'Bearer ya29.test-token'));
});
