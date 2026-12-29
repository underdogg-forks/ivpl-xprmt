<?php

defined('BASEPATH') || exit('No direct script access allowed');

class IntegrationClient
{
    private bool $authenticated = false;

    private IntegrationClientInterface $provider;

    private array $settings;

    public function __construct(IntegrationClientInterface $provider, array $settings)
    {
        $this->provider = $provider;
        $this->settings = self::effectiveSettings($provider, $settings);
    }

    /**
     * What a provider runs with: its own defaults, overlaid with the stored values of the settings its
     * form offers. API URLs, paths and the like are not on the form, so they always come from the
     * provider class, also when an older settings_json still holds a copy of them.
     */
    public static function effectiveSettings(IntegrationClientInterface $provider, array $stored): array
    {
        return array_replace(
            $provider::defaultSettings(),
            array_intersect_key($stored, $provider::settingsSchema())
        );
    }

    public function authenticate(): bool
    {
        if ( ! $this->authenticated) {
            $this->authenticated = $this->provider->authenticate($this->settings);
        }

        return $this->authenticated;
    }

    public function sendInvoice(string $documentPath, array $metadata): array
    {
        $this->ensureAuthenticated();

        return $this->provider->sendInvoice($documentPath, $metadata);
    }

    public function getInvoiceStatus(string $externalId): array
    {
        $this->ensureAuthenticated();

        return $this->provider->getInvoiceStatus($externalId);
    }

    public function receiveInvoices(array $filters = []): array
    {
        $this->ensureAuthenticated();

        return $this->provider->receiveInvoices($filters);
    }

    public function downloadInvoiceDocument(array $invoice): array
    {
        $this->ensureAuthenticated();

        return $this->provider->downloadInvoiceDocument($invoice);
    }

    public function getInvoiceEvents(array $filters = []): array
    {
        $this->ensureAuthenticated();

        return $this->provider->getInvoiceEvents($filters);
    }

    public function lookupParticipant(string $participantId): array
    {
        if ( ! method_exists($this->provider, 'participants')) {
            return ['success' => false, 'response' => ['reachable' => false], 'message' => 'Provider does not support participant lookup'];
        }
        $this->ensureAuthenticated();

        return $this->provider->participants()->lookup($participantId);
    }

    private function ensureAuthenticated(): void
    {
        if ( ! $this->authenticate()) {
            throw new RuntimeException('E-invoicing provider authentication failed.');
        }
    }
}
