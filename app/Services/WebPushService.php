<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PushSubscription;
use App\Models\User;
use Base64Url\Base64Url;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Jose\Component\Core\JWK;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    /**
     * Retourne les clés VAPID (depuis config/.env, ou générées automatiquement dans storage/app/private/vapid.json).
     *
     * @return array{subject: string, publicKey: string, privateKey: string}
     */
    public function getVapidConfig(): array
    {
        $publicKey = config('services.webpush.public_key');
        $privateKey = config('services.webpush.private_key');

        if (empty($publicKey) || empty($privateKey)) {
            $path = storage_path('app/private/vapid.json');

            if (file_exists($path)) {
                $stored = json_decode((string) file_get_contents($path), true);
                $publicKey = $stored['publicKey'] ?? null;
                $privateKey = $stored['privateKey'] ?? null;
            }

            if (empty($publicKey) || empty($privateKey)) {
                $keys = $this->generateVapidKeys();
                $publicKey = $keys['publicKey'];
                $privateKey = $keys['privateKey'];

                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0755, true);
                }

                file_put_contents($path, json_encode([
                    'publicKey' => $publicKey,
                    'privateKey' => $privateKey,
                ], JSON_PRETTY_PRINT));
            }
        }

        $subject = (string) config('services.webpush.subject', '');
        if (!str_starts_with($subject, 'mailto:') && !str_starts_with($subject, 'https://')) {
            $subject = 'mailto:admin@qr-commande.local';
        }

        return [
            'subject' => $subject,
            'publicKey' => (string) $publicKey,
            'privateKey' => (string) $privateKey,
        ];
    }

    public function getPublicKey(): string
    {
        return $this->getVapidConfig()['publicKey'];
    }

    /**
     * Envoie une notification Push à tous les appareils enregistrés lors d'une nouvelle commande payée.
     */
    public function sendNewOrderNotification(Order $order): void
    {
        $subscriptions = PushSubscription::all();
        if ($subscriptions->isEmpty()) {
            return;
        }

        $order->loadMissing('items');

        $typeLabel = $order->order_type?->label() ?? '🪑 Sur table';
        $itemsSummary = $order->items
            ->map(fn ($line) => "{$line->quantite}× {$line->name}")
            ->implode(', ');

        $details = [];
        if ($order->table_label && ($order->order_type?->value ?? 'sur_table') === 'sur_table') {
            $details[] = $order->table_label;
        }
        if ($order->customer_name) {
            $details[] = $order->customer_name;
        }
        if ($order->customer_district) {
            $details[] = $order->customer_district;
        }

        $headerLine = implode(' · ', $details);
        $totalFormatted = number_format((float) $order->total, 0, ',', ' ') . ' F';

        $bodyParts = array_filter([
            $headerLine,
            $itemsSummary,
            "Total : {$totalFormatted}",
        ]);

        $payload = [
            'title' => "Nouvelle commande {$order->ticketNumber()} · {$typeLabel}",
            'body' => implode("\n", $bodyParts),
            'url' => '/admin/kitchen',
            'tag' => 'order-' . $order->id,
            'order_id' => $order->id,
        ];

        $this->dispatchPayload($subscriptions, $payload);
    }

    /**
     * Envoie une notification Push de test aux appareils d'un utilisateur.
     */
    public function sendTestNotification(User $user): int
    {
        $subscriptions = $user->pushSubscriptions()->get();
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $payload = [
            'title' => '🔔 Notifications activées !',
            'body' => 'Cet appareil recevra désormais les alertes dès qu\'une commande est payée.',
            'url' => '/admin/kitchen',
            'tag' => 'test-notification',
        ];

        return $this->dispatchPayload($subscriptions, $payload);
    }

    /**
     * Génère une paire de clés VAPID P-256 compatible Windows/Linux/macOS.
     *
     * @return array{publicKey: string, privateKey: string}
     */
    private function generateVapidKeys(): array
    {
        $jwk = $this->createEcJwk();
        $x = str_pad(Base64Url::decode((string) $jwk->get('x')), 32, "\0", STR_PAD_LEFT);
        $y = str_pad(Base64Url::decode((string) $jwk->get('y')), 32, "\0", STR_PAD_LEFT);
        $d = str_pad(Base64Url::decode((string) $jwk->get('d')), 32, "\0", STR_PAD_LEFT);

        return [
            'publicKey' => Base64Url::encode("\x04" . $x . $y),
            'privateKey' => Base64Url::encode($d),
        ];
    }

    /**
     * Crée une clé éphémère EC P-256 en passant explicitement openssl.cnf si nécessaire sur Windows.
     */
    private function createEcJwk(): JWK
    {
        $options = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $keyResource = @openssl_pkey_new($options);
        if (!$keyResource && ($cnf = $this->findOpenSslConfig())) {
            $options['config'] = $cnf;
            $keyResource = openssl_pkey_new($options);
        }

        if (!$keyResource) {
            throw new \RuntimeException('Impossible de générer la clé EC OpenSSL pour Web Push.');
        }

        $details = openssl_pkey_get_details($keyResource);
        if (!$details || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new \RuntimeException('Impossible de lire les détails de la clé EC OpenSSL.');
        }

        return new JWK([
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => Base64Url::encode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => Base64Url::encode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            'd' => Base64Url::encode(str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT)),
        ]);
    }

    private function findOpenSslConfig(): ?string
    {
        $candidates = [
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf',
            dirname(dirname(dirname(PHP_BINARY))) . '/openssl.cnf',
            'C:/xampp/apache/conf/openssl.cnf',
            'C:/xampp/php/extras/openssl/openssl.cnf',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate && file_exists($candidate)) {
                return realpath($candidate) ?: $candidate;
            }
        }

        return null;
    }

    /**
     * Envoie le payload JSON aux abonnements fournis et supprime ceux expirés.
     */
    private function dispatchPayload($subscriptions, array $payload): int
    {
        $vapid = $this->getVapidConfig();
        $jsonPayload = json_encode($payload);
        $sentCount = 0;

        try {
            $webPush = new WebPush([
                'VAPID' => $vapid,
            ]);

            foreach ($subscriptions as $sub) {
                $subscription = Subscription::create([
                    'endpoint' => $sub->endpoint,
                    'publicKey' => $sub->public_key,
                    'authToken' => $sub->auth_token,
                    'contentEncoding' => $sub->content_encoding ?: 'aes128gcm',
                ]);

                $webPush->queueNotification($subscription, $jsonPayload);
            }

            foreach ($webPush->flush() as $report) {
                $endpoint = $report->getEndpoint();

                if ($report->isSuccess()) {
                    $sentCount++;
                } else {
                    Log::warning('WebPush delivery failed', [
                        'endpoint' => $endpoint,
                        'reason' => $report->getReason(),
                        'expired' => $report->isSubscriptionExpired(),
                    ]);

                    if ($report->isSubscriptionExpired()) {
                        PushSubscription::where('endpoint_hash', hash('sha256', $endpoint))->delete();
                    }
                }
            }

            return $sentCount;
        } catch (\RuntimeException $e) {
            // Sur Windows sans OPENSSL_CONF système, Encryption::createLocalKeyObject() échoue :
            // on bascule alors sur la génération manuelle de clé EC avec config explicite.
            if (str_contains($e->getMessage(), 'Unable to create the local key')) {
                return $this->dispatchWithExplicitOpenSsl($subscriptions, (string) $jsonPayload, $vapid);
            }

            Log::error('Exception WebPush : ' . $e->getMessage());
            return 0;
        } catch (\Throwable $e) {
            Log::error('Exception WebPush : ' . $e->getMessage());
            return 0;
        }
    }

    private function dispatchWithExplicitOpenSsl($subscriptions, string $jsonPayload, array $vapid): int
    {
        $sentCount = 0;
        $validatedVapid = VAPID::validate($vapid);

        foreach ($subscriptions as $sub) {
            try {
                $encoding = ContentEncoding::tryFrom($sub->content_encoding ?: 'aes128gcm') ?? ContentEncoding::aes128gcm;
                $localJwk = $this->createEcJwk();
                $padded = Encryption::padPayload($jsonPayload, Encryption::MAX_COMPATIBILITY_PAYLOAD_LENGTH, $encoding);
                $encrypted = Encryption::deterministicEncrypt(
                    $padded,
                    (string) $sub->public_key,
                    (string) $sub->auth_token,
                    $encoding,
                    [$localJwk],
                    random_bytes(16)
                );

                $headerPrefix = Encryption::getContentCodingHeader(
                    $encrypted['salt'],
                    $encrypted['localPublicKey'],
                    $encoding
                );
                $body = $headerPrefix . $encrypted['cipherText'];

                $audience = parse_url($sub->endpoint, PHP_URL_SCHEME) . '://' . parse_url($sub->endpoint, PHP_URL_HOST);
                $vapidHeaders = VAPID::getVapidHeaders(
                    $audience,
                    $validatedVapid['subject'],
                    $validatedVapid['publicKey'],
                    $validatedVapid['privateKey'],
                    $encoding
                );

                $headers = [
                    'Content-Encoding' => $encoding->value,
                    'TTL' => '2419200',
                    'Authorization' => $vapidHeaders['Authorization'],
                ];

                if ($encoding === ContentEncoding::aesgcm) {
                    $headers['Encryption'] = 'salt=' . Base64Url::encode($encrypted['salt']);
                    $headers['Crypto-Key'] = 'dh=' . Base64Url::encode($encrypted['localPublicKey']) . ';' . $vapidHeaders['Crypto-Key'];
                }

                $response = Http::withHeaders($headers)
                    ->withBody($body, 'application/octet-stream')
                    ->timeout(15)
                    ->post($sub->endpoint);

                if ($response->successful()) {
                    $sentCount++;
                } elseif (in_array($response->status(), [404, 410], true)) {
                    $sub->delete();
                } else {
                    Log::warning('WebPush fallback delivery failed', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Exception WebPush fallback : ' . $e->getMessage());
            }
        }

        return $sentCount;
    }
}
