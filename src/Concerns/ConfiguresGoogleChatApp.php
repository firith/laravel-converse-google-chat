<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat\Concerns;

use Firith\Converse\GoogleChat\ServiceAccount;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

/**
 * Interactive `php artisan converse:setup google-chat` flow.
 *
 * Google offers no API to configure a Chat app, so the wizard validates the service account key with Google,
 * writes the connection's environment variables, prints the exact Cloud console settings and finally checks
 * that the Chat app answers.
 */
trait ConfiguresGoogleChatApp
{
    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'A Google Cloud project in your Google Workspace organization',
            'Permission to create service accounts and configure the Google Chat API',
        ];
    }

    public function setup(Setup $setup): void
    {
        $current = $this->currentServiceAccount();

        if ($current !== null) {
            info("<comment>{$current->email()}</comment> <info>is already configured.</info>");
        }

        if ($current !== null && confirm("Continue setup with {$current->email()}?", hint: 'Choose no to use a different service account key.')) {
            $account = $current;
            $credentials = null;
        } else {
            [$account, $credentials] = $this->askForServiceAccount($setup);
        }

        $projectNumber = $this->askForProjectNumber($account);
        $addon = $this->askIfAddon();
        $usesProjectNumber = ! $addon && $this->askForAudience() === 'project';
        $url = $setup->webhookUrl();

        $values = [
            'audience' => $usesProjectNumber ? $projectNumber : $url,
            'project_number' => $projectNumber,
            'addon' => $addon ? 'true' : 'false',
        ];

        if ($credentials !== null) {
            $values = ['credentials' => $credentials, ...$values];
        }

        $setup->writeEnvironment($values);

        $this->showConsoleSettings($account->projectId() ?? $projectNumber, $url, $addon, $usesProjectNumber);

        $verified = $this->withConfig([...$values, 'credentials' => $credentials ?? $this->config['credentials'] ?? null])
            ->verifyChatApp();

        $name = $setup->bot()->name();

        $setup->finish(
            $verified ? "{$name} is ready in Google Chat" : "{$name} is configured for Google Chat",
            [
                ...($verified ? [] : ['Run this command again to check the connection once the Chat app is saved in the Cloud console.']),
                'In Google Chat, choose New chat → Find apps, then send the app a direct message or @mention it in a space.',
            ],
        );
    }

    protected function currentServiceAccount(): ?ServiceAccount
    {
        /** @var array<string, mixed>|string|null $credentials */
        $credentials = $this->config['credentials'] ?? null;

        if ($credentials === null || $credentials === '' || $credentials === []) {
            return null;
        }

        try {
            return ServiceAccount::from($credentials);
        } catch (DriverException) {
            return null;
        }
    }

    /**
     * Ask for a service account key until Google accepts it, optionally copying it into private storage.
     *
     * @return array{0: ServiceAccount, 1: string}
     */
    protected function askForServiceAccount(Setup $setup): array
    {
        callout('Create a service account', [
            Element::numberedList([
                'Enable the '.Element::link('https://console.cloud.google.com/apis/library/chat.googleapis.com', 'Google Chat API').' in your Google Cloud project',
                'Create a service account on the '.Element::link('https://console.cloud.google.com/iam-admin/serviceaccounts', 'Service accounts').' page. It needs no roles',
                'Open the service account, then choose Keys → Add key → Create new key → JSON',
                'Enter the path of the downloaded key below',
            ]),
        ]);

        while (true) {
            $path = text(
                label: 'Where is the service account JSON key?',
                placeholder: '~/Downloads/my-project-1a2b3c4d5e6f.json',
                required: true,
                validate: fn (string $path): ?string => $this->keyFileError($path),
                transform: fn (string $path): string => $this->expandPath($path),
            );

            $resolved = (string) ServiceAccount::resolvePath($path);
            $account = ServiceAccount::from($resolved);

            try {
                spin(fn (): string => $account->accessToken(), 'Checking the key with Google...');

                break;
            } catch (DriverException $driverException) {
                error($driverException->getMessage());
            }
        }

        return [$account, $this->storeKey($setup, $resolved)];
    }

    protected function keyFileError(string $path): ?string
    {
        $resolved = ServiceAccount::resolvePath($this->expandPath($path));

        if ($resolved === null) {
            return "The file [{$path}] does not exist or is not readable.";
        }

        $key = json_decode((string) file_get_contents($resolved), true);

        return is_array($key) && ($key['type'] ?? null) === 'service_account' && ($key['client_email'] ?? '') !== '' && ($key['private_key'] ?? '') !== ''
            ? null
            : 'This file is not a service account JSON key.';
    }

    protected function expandPath(string $path): string
    {
        $path = trim($path, " \t\n\r\0\x0B\"'");
        $home = (string) getenv('HOME');

        return $home !== '' && Str::startsWith($path, '~/') ? $home.Str::after($path, '~') : $path;
    }

    /**
     * Return the value for the credentials variable: a copy in private storage, or the key's own path.
     */
    protected function storeKey(Setup $setup, string $path): string
    {
        $absolute = storage_path('app/private/google-chat/'.Str::slug($setup->bot()->name()).'-service-account.json');
        $target = Str::startsWith($absolute, base_path().DIRECTORY_SEPARATOR)
            ? Str::after($absolute, base_path().DIRECTORY_SEPARATOR)
            : $absolute;

        if (realpath($path) === realpath($absolute)) {
            return $target;
        }

        if (! confirm("Copy the key to [{$target}]?", hint: 'Files in storage/app/private are not committed to git.')) {
            return (string) realpath($path);
        }

        File::ensureDirectoryExists(dirname($absolute));
        File::copy($path, $absolute);
        File::chmod($absolute, 0600);

        return $target;
    }

    protected function askForProjectNumber(ServiceAccount $account): string
    {
        $projectId = $account->projectId();

        return text(
            label: 'What is the number of your Google Cloud project?',
            placeholder: '123456789012',
            default: (string) ($this->projectNumber() ?? ''),
            required: true,
            validate: fn (string $number): ?string => ctype_digit($number) ? null : 'The project number contains only digits. It is not the project ID.',
            hint: $projectId === null
                ? 'You can find it on the project dashboard of the Cloud console.'
                : "You can find it on the dashboard of the [{$projectId}] project.",
            transform: fn (string $number): string => trim($number),
        );
    }

    protected function askIfAddon(): bool
    {
        return select(
            label: 'How is the Chat app built?',
            options: [
                'classic' => 'Google Chat app with an HTTP endpoint',
                'addon' => 'Google Workspace add-on',
            ],
            default: filter_var($this->config['addon'] ?? false, FILTER_VALIDATE_BOOL) ? 'addon' : 'classic',
            hint: 'Apps created since July 2025 are add-ons unless "Build this Chat app as a Google Workspace add-on" is unchecked.',
        ) === 'addon';
    }

    protected function askForAudience(): string
    {
        return (string) select(
            label: 'Which authentication audience should Google Chat use?',
            options: [
                'project' => 'Project number (recommended)',
                'url' => 'HTTP endpoint URL',
            ],
            default: ctype_digit($this->token('audience')) || $this->token('audience') === '' ? 'project' : 'url',
            hint: 'With the endpoint URL, Chat apps of other projects can also get valid tokens for your URL.',
        );
    }

    protected function showConsoleSettings(string $project, string $url, bool $addon, bool $usesProjectNumber): void
    {
        callout('Configure the Chat app', [
            Element::numberedList([
                'Open the '.Element::link('https://console.cloud.google.com/apis/api/chat.googleapis.com/hangouts-chat?project='.rawurlencode($project), 'Google Chat API configuration'),
                'Enter an app name, an avatar URL and a description',
                $addon
                    ? 'Keep "Build this Chat app as a Google Workspace add-on" checked'
                    : 'Uncheck "Build this Chat app as a Google Workspace add-on"',
                'Under Functionality, enable joining spaces and group conversations',
                "Under Connection settings, choose HTTP endpoint URL and enter {$url}",
                'Set the authentication audience to '.($usesProjectNumber ? 'Project Number' : 'HTTP endpoint URL'),
                'Under Visibility, add the people or groups who may use the app, then save',
            ]),
        ]);
    }

    /**
     * Ask Google whether the Chat app answers with this configuration, as often as the user wants to retry.
     */
    protected function verifyChatApp(): bool
    {
        $label = 'Check the connection to Google Chat now?';

        while (confirm($label, hint: 'Save the configuration in the Cloud console first.')) {
            $error = spin(fn (): ?string => $this->chatAppError(), 'Checking the Chat app with Google...');

            if ($error === null) {
                info('Google Chat accepted the app configuration.');

                return true;
            }

            error($error);

            $label = 'Check again?';
        }

        return false;
    }

    protected function chatAppError(): ?string
    {
        try {
            $this->api('GET', 'spaces', ['pageSize' => 1]);
        } catch (DriverException $driverException) {
            return $driverException->getMessage();
        }

        return null;
    }
}
