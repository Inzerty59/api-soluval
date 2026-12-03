<?php

namespace App\Service\GlobalPre;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client XAT2 V2 du Portail Global PRE (ETAI). Voir Global_PRE_CLA_DMS_VV4.0.docx :
 * identification véhicule (chap. 4), publication stock (7), synchronisation (8),
 * recherche PRE par OE + marque « byOeAndMake » (15), libellés de marque (annexe 17).
 */
class GlobalPreStockService
{
    private const NS = 'http://xat2.etai.fr';
    // Identification du flux auprès d'ETAI (demandé après certification, 2026-11)
    private const PARTNER = '<partner><name>Vitamine T</name><editor dictionary="ETAI:editor" ref="soluval"/><version-code>1.0</version-code></partner>';

    /** Libellés Opisto => libellés imposés par l'annexe 17 du CLA. */
    private const BRANDS = [
        'ALFA ROMEO' => 'ALFA-ROMEO',
        'FORD' => 'FORD (EU)',
        'CHEVROLET' => 'CHEVROLET (EU)',
    ];

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $url,
        private string $applicationId,
        private string $dmsLogin,
        private string $userId,
        private string $garageId,
    ) {
    }

    /**
     * IDs DMS actuellement en stock sur le portail (listPreStockDMSId).
     *
     * @return string[]
     */
    public function listStock(): array
    {
        $xml = $this->call('listPreStockDMSId', '', '');

        return array_map('strval', $xml->xpath('//x:part/x:classification-list/x:classification/@ref') ?: []);
    }

    /**
     * Identifiant PRE du véhicule démonté (identifyPreVehicle), par VIN sinon type mine.
     */
    public function identifyVehicle(?string $vin, ?string $typeMine): ?string
    {
        if ($vin) {
            $ref = 'vin';
            $value = $vin;
        } elseif ($typeMine) {
            $ref = 'vvt';
            $value = $typeMine;
        } else {
            return null;
        }

        $xml = $this->call('identifyPreVehicle', '', sprintf(
            '<vehicle-list><vehicle><alternative-ref-list><classification dictionary="ETAI:vehicle" ref="%s">%s</classification></alternative-ref-list></vehicle></vehicle-list>',
            $ref,
            $this->e($value)
        ));
        $ids = $xml->xpath('//x:identification[@source="pre"]/x:classification-list/x:classification/@ref');

        return $ids ? (string) $ids[0] : null;
    }

    /**
     * Références PRE pour des références OE d'un même véhicule (listPreReferences byOeAndMake).
     *
     * @param string[] $oeRefs
     * @return array<string,string> référence OE envoyée => référence PRE (première trouvée)
     */
    public function findPreReferences(string $brand, string $policeId, array $oeRefs): array
    {
        $parts = '';
        foreach ($oeRefs as $oe) {
            $parts .= sprintf('<part><reference-list><classification ref="%s" source="oe"/></reference-list></part>', $this->e($oe));
        }

        $xml = $this->call('listPreReferences', '<option-list><option>byOeAndMake</option></option-list>', sprintf(
            '<vehicle-list><vehicle><identification-list><identification source="etai"><breakdown-list><classification dictionary="ETAI:vehicle" ref="make"/></breakdown-list><classification-list><classification ref="%s"/></classification-list></identification></identification-list><classification-list><classification dictionary="ETAI:commentType" ref="vehicleRegistrationBook" source="partner">%s</classification></classification-list></vehicle></vehicle-list><part-list>%s</part-list>',
            $this->e($this->brand($brand)),
            $this->e(mb_substr($policeId, 0, 100)),
            $parts
        ));

        $found = [];
        foreach ($xml->xpath('//x:shuttle/x:part-list/x:part') ?: [] as $part) {
            $part->registerXPathNamespace('x', self::NS);
            $pre = $part->xpath('x:reference-list/x:classification[@source="pre"]/@ref');
            // Référence remplacée : ETAI met la nouvelle dans "partner" et celle envoyée dans "old"
            $partner = $part->xpath('x:reference-list/x:classification[@source="old"]/@ref')
                ?: $part->xpath('x:reference-list/x:classification[@source="partner"]/@ref');
            if ($pre && $partner) {
                $found[(string) $partner[0]] ??= (string) $pre[0];
            }
        }

        return $found;
    }

    /**
     * Mise en stock (quantity 1) ou déstockage (quantity 0) en un seul message updatePreStock.
     *
     * @param array<array{dms:string, pre:string, vehicle:string, quantity:int, label?:string, price?:float,
     *     warranty?:int, year?:int, police?:string, mileage?:int, photos?:string[], color?:string, comment?:string}> $parts
     * @return array<string,array{ok:bool, message:string}> par ID DMS
     */
    public function updateStock(array $parts): array
    {
        $vehicles = [];
        $vehicleXml = '';
        $partXml = '';
        foreach ($parts as $p) {
            if (!isset($vehicles[$p['vehicle']])) {
                $vehicles[$p['vehicle']] = 'ID' . (count($vehicles) + 1);
                $vehicleXml .= sprintf(
                    '<vehicle internal-id="%s"><identification-list><identification source="pre"><classification-list><classification ref="%s"/></classification-list></identification></identification-list></vehicle>',
                    $vehicles[$p['vehicle']],
                    $this->e($p['vehicle'])
                );
            }
            $partXml .= $this->partXml($p, $vehicles[$p['vehicle']]);
        }

        $xml = $this->call('updatePreStock', '', '<vehicle-list>' . $vehicleXml . '</vehicle-list><part-list>' . $partXml . '</part-list>');

        $results = [];
        foreach ($xml->xpath('//x:message') ?: [] as $message) {
            $message->registerXPathNamespace('x', self::NS);
            $dms = $message->xpath('x:classification-list/x:classification[@source="dms"]/@ref');
            if ($dms) {
                $results[(string) $dms[0]] = [
                    'ok' => (string) $message->{'message-category'} === 'ack',
                    'message' => trim((string) $message->{'user-description'}),
                ];
            }
        }

        return $results;
    }

    /**
     * Références OE à envoyer au portail (recherche exacte) : alphanumérique, majuscules, la plus probable d'abord.
     * Formats du référentiel ETAI absents d'Opisto (mail d'Aurélien, 2026-12) : Mercedes préfixées « A » ;
     * Suzuki à 10 caractères suffixées « 000 » et PSA à 6 caractères préfixées « 0000 », envoyées en plus de
     * la forme brute que le référentiel connaît aussi pour une partie des pièces.
     *
     * @return string[]
     */
    public static function oeCandidates(string $oe, string $brand = ''): array
    {
        $oe = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $oe));
        $brand = strtoupper(trim($brand));

        return match (true) {
            $oe === '' => [],
            $brand === 'MERCEDES' && ctype_digit($oe[0]) => ['A' . $oe],
            $brand === 'SUZUKI' && strlen($oe) === 10 => [$oe . '000', $oe],
            in_array($brand, ['PEUGEOT', 'CITROEN', 'DS'], true) && strlen($oe) === 6 => [$oe, '0000' . $oe],
            default => [$oe],
        };
    }

    private function partXml(array $p, string $vehicleId): string
    {
        $common = sprintf(
            '<reference-list><classification source="pre" ref="%s"/></reference-list><classification-list><classification source="dms" ref="%s"/></classification-list>',
            $this->e($p['pre']),
            $this->e($p['dms'])
        );
        $link = sprintf('<vehicle-link-list><vehicle-link vehicle-internal-id="%s"/></vehicle-link-list>', $vehicleId);

        if ($p['quantity'] === 0) {
            return '<part>' . $common . '<quantity><amount>0</amount></quantity>' . $link . '</part>';
        }

        $mileage = !empty($p['mileage'])
            ? sprintf('<measure-list><value value-type="mileage"><classification-list><classification dictionary="ETAI:measure" ref="mileageRead">%d</classification></classification-list></value></measure-list>', $p['mileage'])
            : '';

        $uris = '';
        foreach ($p['photos'] ?? [] as $url) {
            if (strlen($url) <= 255) {
                $uris .= sprintf('<uri-service><breakdown-list><classification dictionary="ETAI:resource" ref="photo"/></breakdown-list><uri>%s</uri></uri-service>', $this->e($url));
            }
        }

        $comments = sprintf('<classification dictionary="ETAI:commentType" ref="guarantee" source="PART">%d</classification>', $p['warranty'] ?? 0);
        if (!empty($p['color'])) {
            $comments .= sprintf('<classification dictionary="ETAI:commentType" ref="color">%s</classification>', $this->e(mb_substr($p['color'], 0, 100)));
        }
        $comments .= sprintf('<classification dictionary="ETAI:commentType" ref="vehicleDate">%s</classification>', $this->e((string) ($p['year'] ?? '')));
        $comments .= sprintf('<classification dictionary="ETAI:commentType" ref="vehicleRegistrationBook">%s</classification>', $this->e(mb_substr((string) ($p['police'] ?? ''), 0, 100)));

        return '<part>'
            . sprintf('<label><short-label>%s</short-label></label>', $this->e(mb_substr($p['label'] ?? '', 0, 255)))
            . $common
            . $mileage
            . '<quantity><amount>1</amount></quantity>'
            . sprintf('<price-list><price><breakdown-list><classification dictionary="ETAI:unit" ref="unit"/></breakdown-list><value-list><value value-type="exclTaxes"><amount>%s</amount></value></value-list></price></price-list>', number_format($p['price'] ?? 0, 2, '.', ''))
            . $link
            . ($uris ? '<attachment><uri-list>' . $uris . '</uri-list></attachment>' : '')
            . '<comment-list>'
            . (!empty($p['comment']) ? '<comment>' . $this->e(mb_substr($p['comment'], 0, 255)) . '</comment>' : '')
            . '<classification-list>' . $comments . '</classification-list></comment-list>'
            . '</part>';
    }

    /**
     * Envoie un message XAT2 et lève une exception sur erreur globale
     * (les erreurs propres à une pièce portent son ID DMS et sont laissées à l'appelant).
     */
    private function call(string $verb, string $options, string $shuttle): \SimpleXMLElement
    {
        $body = sprintf(
            '<?xml version="1.0" encoding="UTF-8" standalone="no"?><xat2 xmlns="%s" version="2.0"><session-context><application-id>%s</application-id><dms-login>%s</dms-login><user-shared-id>%s</user-shared-id><garage-shared-id>%s</garage-shared-id></session-context><shuttle><transport>%s<action-list><action><verb>%s</verb>%s</action></action-list></transport>%s</shuttle></xat2>',
            self::NS,
            $this->e($this->applicationId),
            $this->e($this->dmsLogin),
            $this->e($this->userId),
            $this->e($this->garageId),
            self::PARTNER,
            $verb,
            $options,
            $shuttle
        );

        $response = $this->httpClient->request('POST', $this->url, [
            'headers' => ['Content-Type' => 'application/xml', 'Accept-Charset' => 'UTF-8'],
            'body' => $body,
            'timeout' => 300,
        ]);

        $xml = simplexml_load_string($response->getContent());
        if ($xml === false) {
            throw new \RuntimeException(sprintf('[GlobalPre] %s : réponse XAT2 illisible', $verb));
        }
        $xml->registerXPathNamespace('x', self::NS);

        foreach ($xml->xpath('//x:message[x:message-category="error"]') ?: [] as $error) {
            $error->registerXPathNamespace('x', self::NS);
            if (!$error->xpath('x:classification-list/x:classification[@source="dms"]')) {
                throw new \RuntimeException(sprintf('[GlobalPre] %s : %s', $verb, trim((string) $error->{'user-description'})));
            }
        }

        return $xml;
    }

    private function brand(string $brand): string
    {
        $brand = strtoupper(trim($brand));

        return self::BRANDS[$brand] ?? $brand;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
