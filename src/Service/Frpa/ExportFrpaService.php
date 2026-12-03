<?php

namespace App\Service\Frpa;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Génère le CSV de stock FRPA : 12 colonnes, séparateur ";", UTF-8, calqué sur
 * "fichier exemple import stock v2.csv" (mail d'Arthur Corbel du 25/11/2026).
 * Import FRPA en annule-et-remplace : le fichier doit contenir tout le stock.
 */
class ExportFrpaService
{
    private const HEADER = [
        'Ref constr.', 'Etat', 'Prix TTC', 'Frais de port TTC', 'Garantie', 'Nom', 'Id',
        'Kilométrage :', 'Vignette', 'Description', 'Photos', 'Caractéristiques',
    ];

    // ponytail: valeur de l'exemple FRPA, seule valeur connue acceptée ; part_condition Opisto (0/1) non documenté.
    private const ETAT = 'Très bon';

    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{written:int, skipped:array<string,int>}
     * @throws \RuntimeException
     */
    public function export(string $filePath): array
    {
        $out = fopen($filePath, 'w');
        if ($out === false) {
            throw new \RuntimeException('Impossible de créer ' . $filePath);
        }

        fputcsv($out, self::HEADER, ';', '"', '');

        $rows = $this->connection->executeQuery(
            'SELECT external_id, category_name, price, warranty, brand_name, model_name, finish_name,
                    commercial_designation, mileage, engine_code, photos, vignette, description,
                    manufacturer_reference
             FROM part
             WHERE available = 1
             ORDER BY external_id'
        );

        $written = 0;
        $skipped = ['no_ref' => 0, 'no_price' => 0, 'duplicate' => 0];
        $seen = [];

        while (($p = $rows->fetchAssociative()) !== false) {
            $id = (int) $p['external_id'];
            $ref = trim((string) $p['manufacturer_reference']);
            $price = $this->priceTtc($p['price']);

            if (isset($seen[$id])) {
                $skipped['duplicate']++;
                continue;
            }
            if ($ref === '') {
                $skipped['no_ref']++;
                continue;
            }
            if ($price <= 0) {
                $skipped['no_price']++;
                continue;
            }
            $seen[$id] = true;

            $photos = $this->photos($p['photos'], $p['vignette']);

            // Disque plein : sans ce contrôle un fichier tronqué part chez FRPA et remplace tout le stock
            $ok = fputcsv($out, array_map([$this, 'clean'], [
                $ref,
                self::ETAT,
                number_format($price, 2, '.', ''),
                '0.00', // Soluval ne facture pas de frais de port via FRPA
                $p['warranty'],
                $p['category_name'],
                $id,
                $p['mileage'] ?: '',
                $p['vignette'] ?: ($photos[0] ?? ''),
                $p['description'],
                implode(';', $photos),
                implode(' - ', array_filter([
                    $p['brand_name'],
                    $p['model_name'],
                    $p['finish_name'] ?: $p['commercial_designation'],
                    $p['engine_code'],
                ])),
            ]), ';', '"', '');
            if ($ok === false) {
                fclose($out);
                throw new \RuntimeException('Écriture impossible dans ' . $filePath);
            }
            $written++;
        }

        if (!fflush($out) || !fclose($out)) {
            throw new \RuntimeException('Écriture impossible dans ' . $filePath);
        }
        $this->logger->info('[FRPA] Export stock généré', ['file' => $filePath, 'written' => $written, 'skipped' => $skipped]);

        return ['written' => $written, 'skipped' => $skipped];
    }

    /** Prix TTC = OriginPrice (HT) × (1 + VATRate) du champ sérialisé "price". */
    private function priceTtc(?string $serialized): float
    {
        $price = $serialized ? @unserialize($serialized, ['allowed_classes' => false]) : null;
        if (!is_array($price)) {
            return 0.0;
        }

        return round((float) ($price['OriginPrice'] ?? 0) * (1 + (float) ($price['VATRate'] ?? 0) / 100), 2);
    }

    /** @return string[] */
    private function photos(?string $serialized, ?string $vignette): array
    {
        $photos = $serialized ? @unserialize($serialized, ['allowed_classes' => false]) : null;
        $urls = array_values(array_filter(array_map('trim', is_array($photos) ? $photos : [])));
        if (!$urls && $vignette) {
            $urls = [trim($vignette)];
        }

        // Photos séparées par ";" (CSV d'origine du kit FRPA) ; fputcsv met alors le champ entre guillemets.
        return array_map(static fn ($u) => str_replace(';', '%3B', $u), $urls);
    }

    /** Pas de retour à la ligne dans un champ : fputcsv gère ";" et les guillemets. */
    private function clean(mixed $value): string
    {
        return trim(str_replace(["\r", "\n", "\t"], ' ', (string) $value));
    }
}
