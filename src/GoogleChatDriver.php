<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Carbon\CarbonImmutable;
use Firith\Converse\GoogleChat\Concerns\ConfiguresGoogleChatApp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\KeysAccounts;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use stdClass;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * Laravel Converse driver for Google Chat apps that receive interaction events over HTTP.
 *
 * Both the classic Chat app event format and the Google Workspace add-on event format are accepted. Replies are
 * always sent asynchronously through the Chat REST API with app authentication (a service account).
 */
class GoogleChatDriver extends Driver implements KeysAccounts, ProvidesSetup, ReceivesWebhooks, SupportsCreateInlineResponses, SupportsDeleteMessages, SupportsDownloadAttachments, SupportsEditMessages, SupportsGetChannels, SupportsOpenDirectMessages, SupportsSendEphemeralMessages
{
    use ConfiguresGoogleChatApp;
    use RetriesRateLimits;

    public const string DRIVER = 'google-chat';

    protected const string API_URL = 'https://chat.googleapis.com/v1/';

    /** @var array<string, string> */
    protected const array ADDON_PAYLOADS = [
        'messagePayload' => 'MESSAGE',
        'appCommandPayload' => 'APP_COMMAND',
        'buttonClickedPayload' => 'CARD_CLICKED',
        'widgetUpdatedPayload' => 'WIDGET_UPDATED',
        'addedToSpacePayload' => 'ADDED_TO_SPACE',
        'removedFromSpacePayload' => 'REMOVED_FROM_SPACE',
    ];

    protected ?ServiceAccount $serviceAccount = null;

    public function verify(Request $request): bool
    {
        return (new RequestVerifier(
            $this->token('audience'),
            $this->projectNumber(),
        ))->verify($request);
    }

    /**
     * Acknowledge interaction events with an empty JSON object instead of Converse's default empty 204 response.
     *
     * Google Workspace add-ons treat a response without a JSON body as a failure and show "<app> not responding",
     * even though the reply arrives later through the Chat API. Converse calls this only after verify() passed,
     * so the event is queued here exactly as the webhook controller would queue it.
     */
    public function createInlineResponse(Request $request): ?HttpResponse
    {
        if (! $request->isMethod('POST')) {
            return null;
        }

        HandleInboundEvent::dispatch(
            (string) $request->route('bot'),
            $this->connection(),
            $request->isJson() ? $request->json()->all() : (array) $request->post(),
        );

        return response()->json(new stdClass);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, BotEvent>
     */
    public function events(array $payload): iterable
    {
        $event = $this->normalize($payload);

        $events = match ($event['type'] ?? null) {
            'MESSAGE', 'ADDED_TO_SPACE' => is_array($event['message'] ?? null) ? [$this->messageEvent($event)] : [],
            'APP_COMMAND' => [$this->commandEvent($event)],
            'CARD_CLICKED' => [$this->actionEvent($event)],
            default => [],
        };

        yield from $events;
    }

    /**
     * Convert a Google Workspace add-on payload into the classic interaction event shape.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function normalize(array $payload): array
    {
        $chat = $payload['chat'] ?? null;

        if (! is_array($chat)) {
            return $payload;
        }

        foreach (static::ADDON_PAYLOADS as $key => $type) {
            $inner = $chat[$key] ?? null;

            if (! is_array($inner)) {
                continue;
            }

            return array_filter([
                'type' => $type,
                'eventTime' => $chat['eventTime'] ?? null,
                'user' => $chat['user'] ?? null,
                'space' => $inner['space'] ?? data_get($inner, 'message.space') ?? $chat['space'] ?? null,
                'message' => $inner['message'] ?? null,
                'appCommandMetadata' => $inner['appCommandMetadata'] ?? null,
                'common' => $payload['commonEventObject'] ?? null,
            ], fn (mixed $value): bool => $value !== null);
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function messageEvent(array $event): Message|Command
    {
        /** @var array<string, mixed> $message */
        $message = $event['message'];

        if (is_array($message['slashCommand'] ?? null)) {
            return $this->commandEvent($event);
        }

        $isDirectMessage = $this->isDirectMessage($event);
        $thread = $this->thread($event);

        return Message::make(
            thread: $thread,
            text: $this->text($message),
            user: $this->user((array) ($message['sender'] ?? $event['user'] ?? [])),
            sentAt: $this->timestamp($message['createTime'] ?? $event['eventTime'] ?? null),
        )->withMention(! $isDirectMessage || $this->mentionsApp($message))
            ->withDirectMessage($isDirectMessage)
            ->withId(isset($message['name']) ? (string) $message['name'] : null)
            ->withEventId(isset($message['name']) ? (string) $message['name'] : null)
            ->withAttachments($this->attachments($message));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function commandEvent(array $event): Command
    {
        $message = (array) ($event['message'] ?? []);
        $commandId = (string) (data_get($event, 'appCommandMetadata.appCommandId') ?? data_get($message, 'slashCommand.commandId') ?? '');
        $name = $this->commandName($message, $commandId);

        $arguments = $this->text($message);

        if (Str::startsWith(Str::lower($arguments), '/'.Str::lower($name))) {
            $arguments = Str::trim(Str::substr($arguments, Str::length($name) + 1));
        }

        return new Command(
            thread: $this->thread($event),
            name: $name,
            user: $this->user((array) ($event['user'] ?? $message['sender'] ?? [])),
            text: $arguments,
            eventId: isset($message['name']) ? (string) $message['name'] : $this->eventId($event, 'command', $commandId),
            raw: $event,
            isDirectMessage: $this->isDirectMessage($event),
        );
    }

    /**
     * Resolve a command name from its slash command annotation, the configured command map, or its ID.
     *
     * @param  array<string, mixed>  $message
     */
    protected function commandName(array $message, string $commandId): string
    {
        $annotation = collect((array) ($message['annotations'] ?? []))
            ->first(fn (mixed $annotation): bool => data_get($annotation, 'type') === 'SLASH_COMMAND');

        $name = (string) (data_get($annotation, 'slashCommand.commandName') ?? '');

        if ($name === '') {
            $name = (string) ($this->commands()[$commandId] ?? '');
        }

        return $name === '' ? 'command-'.$commandId : Str::ltrim($name, '/');
    }

    /**
     * @return array<int|string, string>
     */
    protected function commands(): array
    {
        return array_map(strval(...), (array) ($this->config['commands'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function actionEvent(array $event): Action
    {
        $common = (array) ($event['common'] ?? []);
        $parameters = $this->parameters($event, $common);

        $actionId = (string) ($parameters[CardRenderer::ACTION_PARAMETER]
            ?? $common['invokedFunction']
            ?? data_get($event, 'action.actionMethodName')
            ?? 'google_chat_action');

        $value = $parameters[CardRenderer::VALUE_PARAMETER] ?? $this->formValue($common, $actionId);

        return new Action(
            thread: $this->thread($event),
            actionId: $actionId,
            user: $this->user((array) ($event['user'] ?? [])),
            value: $value,
            messageId: data_get($event, 'message.name'),
            eventId: $this->eventId($event, 'action', $actionId, (string) $value),
            raw: $event,
            isDirectMessage: $this->isDirectMessage($event),
        );
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $common
     * @return array<string, string>
     */
    protected function parameters(array $event, array $common): array
    {
        $parameters = array_map(strval(...), array_filter((array) ($common['parameters'] ?? []), is_scalar(...)));

        foreach ((array) data_get($event, 'action.parameters', []) as $parameter) {
            if (is_array($parameter) && isset($parameter['key'])) {
                $parameters[(string) $parameter['key']] ??= (string) ($parameter['value'] ?? '');
            }
        }

        return $parameters;
    }

    /**
     * @param  array<string, mixed>  $common
     */
    protected function formValue(array $common, string $actionId): ?string
    {
        $value = $common['formInputs'][$actionId]['stringInputs']['value'][0] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function eventId(array $event, string ...$parts): string
    {
        return hash('sha256', implode('|', [
            data_get($event, 'message.name', ''),
            data_get($event, 'user.name', ''),
            $event['eventTime'] ?? '',
            ...$parts,
        ]));
    }

    /**
     * Direct messages share one conversation thread; spaces use the Chat thread of the message.
     *
     * @param  array<string, mixed>  $event
     */
    protected function thread(array $event): Thread
    {
        $space = (string) (data_get($event, 'space.name') ?? data_get($event, 'message.space.name') ?? '');

        if ($this->isDirectMessage($event)) {
            return new Thread($this->connection(), $space, directMessage: true);
        }

        $thread = data_get($event, 'message.thread.name');

        return new Thread($this->connection(), $space, is_string($thread) && $thread !== '' ? $thread : null);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function isDirectMessage(array $event): bool
    {
        $space = (array) ($event['space'] ?? data_get($event, 'message.space') ?? []);

        return ($space['spaceType'] ?? null) === 'DIRECT_MESSAGE'
            || ($space['type'] ?? null) === 'DM'
            || ($space['singleUserBotDm'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function mentionsApp(array $message): bool
    {
        return collect((array) ($message['annotations'] ?? []))->contains(
            fn (mixed $annotation): bool => data_get($annotation, 'type') === 'USER_MENTION'
                && data_get($annotation, 'userMention.user.type') === 'BOT',
        );
    }

    /**
     * The message text with the app's own mention removed.
     *
     * @param  array<string, mixed>  $message
     */
    protected function text(array $message): string
    {
        return Str::trim((string) ($message['argumentText'] ?? $message['text'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function user(array $data): User
    {
        $isBot = ($data['type'] ?? null) === 'BOT';

        return new User(
            id: (string) ($data['name'] ?? ''),
            name: isset($data['displayName']) ? (string) $data['displayName'] : null,
            username: isset($data['email']) ? (string) $data['email'] : null,
            isBot: $isBot,
            isSelf: $isBot,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $message): Collection
    {
        return collect((array) ($message['attachment'] ?? []))
            ->filter(fn (mixed $attachment): bool => is_array($attachment)
                && (string) data_get($attachment, 'attachmentDataRef.resourceName', '') !== '')
            ->map(fn (array $attachment): Attachment => new Attachment(
                type: AttachmentType::fromMimeType($mimeType = (string) ($attachment['contentType'] ?? Attachment::DEFAULT_MIME_TYPE)),
                mimeType: $mimeType,
                name: isset($attachment['contentName']) ? (string) $attachment['contentName'] : null,
                id: (string) data_get($attachment, 'attachmentDataRef.resourceName'),
            ))
            ->values();
    }

    protected function timestamp(mixed $timestamp): CarbonImmutable
    {
        try {
            return is_string($timestamp) && $timestamp !== ''
                ? CarbonImmutable::parse($timestamp)->utc()
                : CarbonImmutable::now('UTC');
        } catch (Throwable) {
            return CarbonImmutable::now('UTC');
        }
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, fn (): SentMessage => $this->createMessage($thread, $this->body($content)));
    }

    public function sendEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        return $this->forThread($thread, fn (): SentMessage => $this->createMessage($thread, [
            ...$this->body($content),
            'privateMessageViewer' => ['name' => $this->userName($to->id())],
        ]));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function createMessage(Thread $thread, array $body): SentMessage
    {
        $query = [];

        if ($thread->id() !== null) {
            $body['thread'] = ['name' => $thread->id()];
            $query['messageReplyOption'] = 'REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD';
        }

        $result = $this->api('POST', $thread->channel()->id().'/messages', $query, $body);

        return new SentMessage($thread, (string) ($result['name'] ?? ''), $result);
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $messageId, $content): SentMessage {
            $result = $this->api('PATCH', $messageId, ['updateMask' => 'text,cards_v2'], [
                'text' => '',
                'cardsV2' => [],
                ...$this->body($content),
            ]);

            return new SentMessage($thread, $messageId, $result);
        });
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('DELETE', $messageId);
    }

    public function openDirectMessage(string $recipient): Thread
    {
        $space = $this->api('GET', 'spaces:findDirectMessage', ['name' => $this->userName($recipient)]);

        return new Thread($this->connection(), (string) ($space['name'] ?? ''), directMessage: true);
    }

    public function getChannel(string $id): Channel
    {
        $space = $this->api('GET', $id);
        $isDirectMessage = $this->isDirectMessage(['space' => $space]);
        $members = data_get($space, 'membershipCount.joinedDirectHumanUserCount');

        return new Channel(
            id: (string) ($space['name'] ?? $id),
            name: isset($space['displayName']) && $space['displayName'] !== '' ? (string) $space['displayName'] : null,
            isDirectMessage: $isDirectMessage,
            memberCount: is_numeric($members) ? (int) $members : null,
        );
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $resource = (string) $attachment->id();

        try {
            return $this->downloader()->fetch(
                static::API_URL.'media/'.$resource.'?alt=media',
                ['Authorization' => 'Bearer '.$this->serviceAccount()->accessToken()],
                $maxBytes,
                $timeout,
            );
        } catch (AttachmentException $attachmentException) {
            throw $attachmentException;
        } catch (Throwable) {
            throw new AttachmentException("Unable to download the Google Chat attachment [{$resource}].");
        }
    }

    public function accountKey(User $user): ?string
    {
        return $user->isBot() || ! Str::startsWith($user->id(), 'users/') ? null : $user->id();
    }

    public function mention(User|string $user): Markdown
    {
        return Markdown::make('<'.$this->userName($this->userId($user)).'>');
    }

    /**
     * @return array<string, mixed>
     */
    protected function body(Card|Markdown|string $content): array
    {
        return match (true) {
            $content instanceof Card => CardRenderer::render($content, $this->actionFunction()),
            $content instanceof Markdown => ['text' => MarkdownRenderer::render($content->content())],
            default => ['text' => $content],
        };
    }

    /**
     * Workspace add-ons route card clicks to an endpoint URL instead of a function name.
     */
    protected function actionFunction(): ?string
    {
        if (! filter_var($this->config['addon'] ?? false, FILTER_VALIDATE_BOOL)) {
            return null;
        }

        $url = (string) ($this->config['endpoint_url'] ?? $this->token('audience'));

        return Str::startsWith($url, 'https://') ? $url : null;
    }

    protected function userName(string $user): string
    {
        return Str::startsWith($user, 'users/') ? $user : 'users/'.$user;
    }

    protected function projectNumber(): ?string
    {
        $projectNumber = (string) ($this->config['project_number'] ?? '');

        if ($projectNumber === '' && ctype_digit($this->token('audience'))) {
            return $this->token('audience');
        }

        return $projectNumber === '' ? null : $projectNumber;
    }

    protected function serviceAccount(): ServiceAccount
    {
        /** @var array<string, mixed>|string|null $credentials */
        $credentials = $this->config['credentials'] ?? null;

        return $this->serviceAccount ??= ServiceAccount::from($credentials);
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    protected function api(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = static::API_URL.$path.($query === [] ? '' : '?'.http_build_query($query));

        try {
            $request = Http::withToken($this->serviceAccount()->accessToken())
                ->timeout(static::API_TIMEOUT)
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->acceptJson()
                ->asJson();

            $response = $request->send($method, $url, $body === null ? [] : ['json' => $body])->throw();
        } catch (RequestException $requestException) {
            throw $this->requestFailed(sprintf(
                'Google Chat API call [%s %s] failed with status [%d] and error [%s].',
                $method,
                $path,
                $requestException->response->status(),
                (string) $requestException->response->json('error.message', 'unknown error'),
            ), $requestException->response);
        } catch (ConnectionException $connectionException) {
            throw new DriverException('Unable to reach the Google Chat API: '.$connectionException->getMessage());
        }

        return (array) $response->json();
    }

    protected function rateLimitDelay(Response $response): ?int
    {
        if (! $response->tooManyRequests()) {
            return null;
        }

        return static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK;
    }
}
