---
name: converse-google-chat-development
description: >
  Connect a Laravel Converse bot to Google Chat with the firith/converse-google-chat driver: configure the
  "google-chat" connection, run the setup wizard, send messages and cards, and debug webhook verification.
license: MIT
metadata:
  author: Simon Balázs
---

# Google Chat for Laravel Converse

Use this skill when a Laravel application uses `laravel/converse` and a bot should answer in Google Chat, or when a Google Chat webhook returns 404 or the app shows "not responding".

## Primary Goal

- add the `google-chat` driver to an existing Converse setup in the smallest correct way

## Workflow

### 1. Check prerequisites

- Laravel 13, PHP 8.4 with `ext-openssl`, `laravel/converse` ^1.0
- a running queue worker and a cache store with atomic locks (Converse handles webhooks on the queue)

### 2. Add the connection

Add to `config/converse.php` under `connections`:

```php
'google-chat' => [
    'driver' => 'google-chat',
    'credentials' => env('GOOGLE_CHAT_CREDENTIALS'),
    'audience' => env('GOOGLE_CHAT_AUDIENCE'),
    'project_number' => env('GOOGLE_CHAT_PROJECT_NUMBER'),
    'addon' => env('GOOGLE_CHAT_ADDON', false),
    'commands' => [],
],
```

- `credentials`: service account JSON key as a path (absolute or relative to the project root), a JSON string, or an array
- `audience`: the Cloud project number (recommended for classic apps) or the endpoint URL; without it every request is rejected with 404
- Workspace add-ons: `addon` true, `audience` the endpoint URL, `project_number` required

### 3. Register the bot on the connection

```php
Converse::agent('assistant', Assistant::class)
    ->connections(['web', 'google-chat']);
```

The webhook URL is `https://<domain>/converse/{bot}/google-chat`.

### 4. Configure Google Chat

- prefer `php artisan converse:setup google-chat` (add `--bot=<name>` with several bots); it writes the `GOOGLE_CHAT_*` variables and prints the Cloud Console values
- the Chat API configuration page must be filled in by hand; restart queue workers afterwards

## Sending

- `$thread->send('text')`, `$thread->send(Markdown::make('**bold**'))`, `$thread->send(Card::make(...))`
- `$thread->sendEphemeral('text', $user)` for private messages
- `Card::withRaw('google-chat', [...])` passes Chat message fields such as `cardsV2` through unchanged
- check `$thread->supports(Capability::...)` before reactions, typing indicators, history, or sending attachments: these are unsupported with app authentication

## Testing

- use `Converse::fake()` and `Converse::incoming()` with the `google-chat` connection in application tests

## Anti-patterns

- do not use the endpoint URL audience for classic Chat apps; other projects can obtain tokens for that URL
- do not expect synchronous replies (dialogs, `actionResponse`); every reply is sent asynchronously
- do not configure Workload Identity or Application Default Credentials; a service account key is required
- do not commit the service account key; keep it in `storage/app/private` or a secrets path
