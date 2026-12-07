<?php

namespace App\Service\Appropo;

use App\Entity\AppropoOrder;
use App\Repository\AppropoOrderRepository;
use App\Service\AuthenticationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class AppropoOrderService
{
    private const CASSE_ID = 4672;
    private const ORIGIN = 2;
    private const PLATFORM_NAME = 'Appropo';
    // Toutes les commandes Appropo sont facturées au même client Opisto (contact@appropo.fr)
    private const BILLING_ACCOUNT = 'DLA SOLUTIONS (Appropo)';
    // Le billing_address d'Appropo contient le garage livré : la facturation reprend la fiche client Opisto de DLA
    private const BILLING_ADDRESS = [
        'City' => 'ELVEN',
        'Country' => ['Name' => 'FRANCE', 'ISOCode' => 'FR'],
        'Email' => 'compta@dla-solutions.fr',
        'Firstname' => 'SOLUTIONS',
        'Lastname' => 'DLA',
        'Phone1' => '02 98 35 44 07',
        'PostCode' => '56250',
        'Street' => 'Le Penrho',
        'StreetAdditionnal' => '',
        'CompanyName' => 'DLA SOLUTIONS',
    ];
    private const OPISTO_API = 'https://api.opisto.fr/v2.15';
    private const COUNTRIES = [
        'FR' => 'FRANCE', 'BE' => 'BELGIQUE', 'ES' => 'ESPAGNE', 'IT' => 'ITALIE',
        'LU' => 'LUXEMBOURG', 'PT' => 'PORTUGAL', 'CH' => 'SUISSE', 'DE' => 'ALLEMAGNE',
    ];

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private AuthenticationService $authService,
        private AppropoOrderRepository $appropoOrderRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Crée client + commande Opisto pour une commande Appropo (pre_id = Opisto Part Key = part.external_id).
     * Idempotent sur order.id ; lève une exception si Opisto échoue pour qu'Appropo réessaie.
     */
    public function processOrder(array $orderData): void
    {
        // Temporaire : voir ce qu'Appropo envoie réellement (billing_address, customer)
        $this->logger->info('[Appropo] Payload reçue', ['payload' => $orderData]);

        $orderId = $orderData['order']['id'] ?? null;
        if (!$orderId) {
            $this->logger->error('[Appropo] order.id manquant, commande ignorée', ['payload' => $orderData]);
            return;
        }

        if ($this->appropoOrderRepository->existsByOrderId($orderId)) {
            $this->logger->info('[Appropo] Commande déjà traitée (idempotence)', ['order_id' => $orderId]);
            return;
        }

        $clientId = $this->getOrCreateOpistoClient($orderData['customer'] ?? []);
        if (!$clientId) {
            throw new \RuntimeException("Client Opisto introuvable/non créé pour la commande $orderId");
        }

        $opistoOrderId = $this->createOpistoOrder($orderData, $clientId);

        $this->entityManager->persist(new AppropoOrder($orderId, $opistoOrderId));
        $this->entityManager->flush();

        $this->logger->info('[Appropo] Commande traitée', [
            'order_id' => $orderId,
            'client_id' => $clientId,
            'opisto_order_id' => $opistoOrderId,
            'amount' => (float) ($orderData['order']['total_amount_ttc'] ?? 0),
        ]);
        $this->logger->info('[Orders] Commande enregistrée', [
            'source' => 'Appropo',
            'order_id' => $orderId,
            'opisto_order_id' => $opistoOrderId,
            'amount' => (float) ($orderData['order']['total_amount_ttc'] ?? 0),
        ]);
    }

    private function getOrCreateOpistoClient(array $customer): ?int
    {
        $email = $customer['email'] ?? null;
        if (!$email) {
            $this->logger->error('[Appropo] Email client manquant', ['customer' => $customer]);
            return null;
        }

        $headers = ['Token' => $this->authService->getValidToken()];

        $found = json_decode($this->httpClient->request('GET', self::OPISTO_API . '/clients?email=' . urlencode($email), [
            'headers' => $headers,
        ])->getContent(false), true);

        if (!empty($found['Clients'][0]['Id'])) {
            return $found['Clients'][0]['Id'];
        }

        $created = $this->httpClient->request('POST', self::OPISTO_API . '/clients', [
            'headers' => $headers,
            'json' => [
                'Email' => $email,
                'Firstname' => $customer['firstname'] ?? $customer['company'] ?? 'N/A',
                'Lastname' => $customer['lastname'] ?? '',
            ],
        ])->toArray();

        return !empty($created['ObjectCreated']) ? ($created['ObjectIdCreated'] ?? null) : null;
    }

    private function createOpistoOrder(array $orderData, int $clientId): int
    {
        $orderId = $orderData['order']['id'];
        $headers = ['Token' => $this->authService->getValidToken()];

        $payload = $this->buildOpistoPayload($orderData, $clientId);
        // Temporaire : à retirer avec le log « Payload reçue »
        $this->logger->info('[Appropo] Payload envoyée à Opisto', ['order_id' => $orderId, 'payload' => $payload]);

        $response = $this->httpClient->request('POST', self::OPISTO_API . '/orders', [
            'headers' => $headers,
            'json' => $payload,
        ])->getContent(false);

        // Opisto renvoie -1 si une pièce (Parts[].Key) est inconnue
        if (!is_numeric($response) || (int) $response <= 0) {
            throw new \RuntimeException("Commande $orderId refusée par Opisto (pièce inconnue ?) : $response");
        }
        $opistoOrderId = (int) $response;

        // Paiement : non bloquant, la commande existe déjà côté Opisto
        $amount = (float) ($orderData['order']['total_amount_ttc'] ?? 0);
        try {
            $details = $this->httpClient->request('GET', self::OPISTO_API . "/orders/$opistoOrderId", ['headers' => $headers])->toArray();
            $paymentId = $details['Payment']['Id'] ?? null;
            if ($paymentId && $amount > 0) {
                $this->httpClient->request('PUT', self::OPISTO_API . "/orders/$opistoOrderId/payments/$paymentId", [
                    'headers' => $headers,
                    'json' => ['Amount' => $amount, 'TypePayment' => 0],
                ])->getContent(false);
            } else {
                $this->logger->warning('[Appropo] Paiement non mis à jour', ['opisto_order_id' => $opistoOrderId, 'payment_id' => $paymentId, 'amount' => $amount]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Appropo] Erreur mise à jour paiement', ['opisto_order_id' => $opistoOrderId, 'error' => $e->getMessage()]);
        }

        return $opistoOrderId;
    }

    private function buildOpistoPayload(array $orderData, int $clientId): array
    {
        $customer = $orderData['customer'] ?? [];
        $shipping = $orderData['shipping_address'] ?? $orderData['billing_address'] ?? [];
        $orderId = $orderData['order']['id'];

        $address = fn (array $a) => [
            'City' => $a['city'] ?? '',
            'Country' => [
                'Name' => self::COUNTRIES[strtoupper($a['country'] ?? 'FR')] ?? 'INCONNU',
                'ISOCode' => $a['country'] ?? 'FR',
            ],
            'Email' => $customer['email'] ?? '',
            'Firstname' => $customer['firstname'] ?? $customer['company'] ?? 'N/A',
            'Lastname' => $customer['lastname'] ?? '',
            'Phone1' => $customer['phone'] ?? '',
            'PostCode' => $a['zip_code'] ?? '',
            'Street' => trim(($a['address'] ?? '') . ' ' . ($a['address2'] ?? '')),
            'StreetAdditionnal' => '',
            // Appropo envoie la société dans "name" (clés : name, address, address2, zip_code, city, country)
            'CompanyName' => $a['company'] ?? $a['name'] ?? '',
        ];

        $p = self::PLATFORM_NAME;
        $comment = "Commande $p\n\n⚠️ CONSIGNE ⚠️\n\n"
            . "Merci de bien respecter impérativement l'adresse de livraison indiquée sur la commande.\n\n"
            . "À noter : " . self::BILLING_ACCOUNT . " est uniquement le compte de facturation.\n\n"
            . "La commande doit être passée en BON DE LIVRAISON et non en FACTURE.\n\n"
            . "Merci de valider sur la plateforme l'expédition.\n\n"
            . "Numéro de commande $p : #$orderId";
        foreach (['delivery_note_url' => 'Bon de livraison', 'purchase_order_url' => 'Bon de commande'] as $key => $label) {
            if (!empty($orderData['order'][$key])) {
                $comment .= "\n\n$label : " . $orderData['order'][$key];
            }
        }

        $parts = [];
        foreach ($orderData['items'] ?? [] as $item) {
            if (!empty($item['pre_id'])) {
                $parts[] = ['Key' => $item['pre_id'], 'Value' => (float) ($item['discount_amount_ttc'] ?? 0)];
            }
        }

        // Opisto affiche la raison sociale de livraison comme compte de facturation : le garage va dans le nom
        $delivery = $address($shipping);
        if (!empty($shipping['name'])) {
            $delivery = ['Firstname' => '', 'Lastname' => $shipping['name'], 'CompanyName' => ''] + $delivery;
        }

        return [
            'BillingAddress' => self::BILLING_ADDRESS,
            'DeliveryAddress' => $delivery,
            'CasseId' => self::CASSE_ID,
            'ClientId' => $clientId,
            'Comment' => $comment,
            'Origin' => self::ORIGIN,
            'ShippingStatus' => 1,
            'Status' => 1,
            'ToSend' => true,
            'IsFreeShipping' => true,
            'Parts' => $parts,
        ];
    }
}
