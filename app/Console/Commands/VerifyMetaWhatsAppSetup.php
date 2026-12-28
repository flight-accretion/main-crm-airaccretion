<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\MetaCloud\MetaWhatsAppCloudClient;
use Illuminate\Console\Command;

/**
 * Read-only checks (GET only) before native catalog sending can be approved:
 * the Sales sender number, the WhatsApp Business Account's numbers, connected
 * catalogs, subscribed webhook apps and commerce settings.
 *
 * Never sends a message, never registers, migrates or (un)subscribes anything
 * and never prints a token or paging URL.
 */
class VerifyMetaWhatsAppSetup extends Command
{
    protected $signature = 'meta:whatsapp-verify';

    protected $description = 'Read-only verification of the Sales WhatsApp Cloud API sender, catalog connection and webhook subscriptions';

    public function handle(MetaWhatsAppCloudClient $client): int
    {
        $wabaId = trim((string) config('meta_whatsapp.waba_id'));
        $phoneNumberId = trim((string) config('meta_whatsapp.sales_phone_number_id'));
        $catalogId = trim((string) config('meta_catalog.catalog_id'));
        $blockers = [];

        $this->line('Configuration: WABA '.($wabaId !== '' ? 'set' : 'missing')
            .', Sales phone number ID '.($phoneNumberId !== '' ? 'set' : 'missing')
            .', messaging token '.(trim((string) config('meta_whatsapp.access_token')) !== '' ? 'set' : 'missing')
            .', catalog ID '.($catalogId !== '' ? $catalogId : 'missing'));

        if ($wabaId === '' || $phoneNumberId === '' || trim((string) config('meta_whatsapp.access_token')) === '' || $catalogId === '') {
            $this->error('HOLD: messaging configuration is incomplete.');

            return self::FAILURE;
        }

        $phone = $client->phoneNumber($phoneNumberId);
        $this->report('Sales sender number', $phone, fn ($data) => sprintf(
            '%s (%s), platform %s, status %s, quality %s',
            $data['display_phone_number'] ?? '?',
            $data['verified_name'] ?? '?',
            $data['platform_type'] ?? '?',
            $data['status'] ?? '?',
            $data['quality_rating'] ?? '?'
        ));

        if (!$phone['ok']) {
            $blockers[] = 'Sales phone number is not readable with this token ('.$phone['error_category'].').';
        } elseif (strtoupper((string) ($phone['data']['platform_type'] ?? '')) !== 'CLOUD_API') {
            $blockers[] = 'Sales number is not on the Cloud API platform; direct sending is not possible without migration (not permitted).';
        }

        $numbers = $client->wabaPhoneNumbers($wabaId);
        $this->report('WABA phone numbers', $numbers, fn ($data) => collect($data['data'] ?? [])->map(fn ($n) => ($n['id'] ?? '?').' '.($n['display_phone_number'] ?? ''))->implode(', '));

        if ($numbers['ok'] && !collect($numbers['data']['data'] ?? [])->contains(fn ($n) => (string) ($n['id'] ?? '') === $phoneNumberId)) {
            $blockers[] = 'The Sales phone number ID does not belong to the configured WABA.';
        }

        $catalogs = $client->wabaProductCatalogs($wabaId);
        $this->report('Connected catalogs', $catalogs, fn ($data) => collect($data['data'] ?? [])->map(fn ($c) => ($c['id'] ?? '?').' '.($c['name'] ?? ''))->implode(', ') ?: 'none');

        if (!$catalogs['ok'] || !collect($catalogs['data']['data'] ?? [])->contains(fn ($c) => (string) ($c['id'] ?? '') === $catalogId)) {
            $blockers[] = 'Catalog '.$catalogId.' is not confirmed as connected to the WABA.';
        }

        $apps = $client->wabaSubscribedApps($wabaId);
        $this->report('Webhook subscribed apps', $apps, fn ($data) => collect($data['data'] ?? [])->map(fn ($a) => data_get($a, 'whatsapp_business_api_data.name', data_get($a, 'name', '?')))->implode(', ') ?: 'none');

        $commerce = $client->commerceSettings($phoneNumberId);
        $this->report('Commerce settings', $commerce, fn ($data) => collect($data['data'] ?? [])->map(fn ($s) => 'catalog visible: '.json_encode($s['is_catalog_visible'] ?? null).', cart: '.json_encode($s['is_cart_enabled'] ?? null))->implode('; ') ?: 'none');

        if ($blockers === []) {
            $this->info('No blocker found by read-only checks. A controlled test send to an authorized internal recipient is still required before activation.');

            return self::SUCCESS;
        }

        $this->error('HOLD:');

        foreach ($blockers as $blocker) {
            $this->line(' - '.$blocker);
        }

        return self::FAILURE;
    }

    private function report(string $label, array $result, callable $describe): void
    {
        if ($result['ok']) {
            $this->line($label.': '.$describe($result['data']));

            return;
        }

        $this->warn($label.': not readable (HTTP '.($result['http_status'] ?? '-').', '.$result['error_category'].', code '.$result['error_code'].')');
    }
}
