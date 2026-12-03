<?php

namespace App\Command;

use App\Service\GlobalPre\GlobalPreStockService;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Synchronise le stock avec le Portail Global PRE (CLA chap. 8) :
 * 1. listPreStockDMSId : ce que le portail a en stock ;
 * 2. déstocke ce qui n'est plus disponible chez nous ;
 * 3. publie les pièces disponibles absentes du portail, véhicule par véhicule
 *    (identifyPreVehicle -> listPreReferences byOeAndMake -> updatePreStock).
 */
class GlobalPreStockCommand extends Command
{
    protected static $defaultName = 'app:globalpre:stock';

    /** Prix HT minimum accepté par le portail (CLA 7.2.1). */
    private const MIN_PRICE = 9.0;

    /** Statuts non retentés sans --retry. */
    private const SKIPPED = ['rejected', 'no_vehicle', 'no_reference', 'low_price'];

    private const MAX_VEHICLE_PHOTOS = 2;

    public function __construct(
        private GlobalPreStockService $pre,
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
        parent::__construct(self::$defaultName);
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Publie/déstocke les pièces sur le Portail Global PRE (XAT2).')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre max de véhicules à publier sur ce passage.', 50)
            ->addOption('vehicle', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Ne publier que ce(s) n° de livre de police.')
            ->addOption('retry', null, InputOption::VALUE_NONE, 'Retente les pièces déjà en échec (' . implode(', ', self::SKIPPED) . ').')
            ->addOption('no-destock', null, InputOption::VALUE_NONE, 'Ne déstocke rien.')
            ->addOption('resend', null, InputOption::VALUE_NONE, 'Renvoie aussi les pièces déjà sur le portail (mise à jour photos, prix…).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Interroge le portail (lecture seule) sans updatePreStock ni écriture en base.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $onPortal = array_flip($this->pre->listStock());
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('%d pièces en stock sur le portail.', count($onPortal)));

        if (!$input->getOption('no-destock')) {
            $this->destock($onPortal, $dryRun, $output);
        }

        $this->publish($onPortal, $input, $dryRun, $output);

        return Command::SUCCESS;
    }

    private function destock(array $onPortal, bool $dryRun, OutputInterface $output): void
    {
        if (!$onPortal) {
            return;
        }

        $available = array_flip($this->connection->fetchFirstColumn(
            'SELECT external_id FROM part WHERE available = 1 AND external_id IN (?)',
            [array_keys($onPortal)],
            [Connection::PARAM_INT_ARRAY]
        ));
        $gone = array_diff_key($onPortal, $available);
        if (!$gone) {
            return;
        }

        $known = $this->connection->fetchAllAssociative(
            'SELECT external_id, pre_reference, pre_vehicle_id FROM global_pre_stock WHERE external_id IN (?) AND pre_reference IS NOT NULL AND pre_vehicle_id IS NOT NULL',
            [array_keys($gone)],
            [Connection::PARAM_INT_ARRAY]
        );
        if (count($known) < count($gone)) {
            // Référence PRE inconnue (pièce publiée hors de cette commande) : déstockage impossible.
            $this->logger->warning('[GlobalPre] Pièces à déstocker sans référence PRE connue', ['count' => count($gone) - count($known)]);
        }

        $output->writeln(sprintf('%d pièces à déstocker.', count($known)));
        if ($dryRun || !$known) {
            return;
        }

        $parts = array_map(static fn ($r) => [
            'dms' => (string) $r['external_id'],
            'pre' => $r['pre_reference'],
            'vehicle' => $r['pre_vehicle_id'],
            'quantity' => 0,
        ], $known);

        try {
            $results = $this->pre->updateStock($parts);
        } catch (\Throwable $e) {
            $this->logger->error($e->getMessage());
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return;
        }

        $removed = array_keys(array_filter($results, static fn ($r) => $r['ok']));
        if ($removed) {
            $this->connection->executeStatement('DELETE FROM global_pre_stock WHERE external_id IN (?)', [$removed], [Connection::PARAM_INT_ARRAY]);
        }
        $output->writeln(sprintf('<info>%d pièces déstockées.</info>', count($removed)));
    }

    private function publish(array $onPortal, InputInterface $input, bool $dryRun, OutputInterface $output): void
    {
        $vehicles = $input->getOption('vehicle');
        $where = $vehicles ? ' AND p.police_id IN (?)' : '';
        if (!$input->getOption('retry')) {
            $where .= " AND (s.status IS NULL OR s.status NOT IN ('" . implode("','", self::SKIPPED) . "'))";
        }

        // "NT"/"SN"/"NC" : pas de vraie référence OE côté Opisto, byOeAndMake ne peut rien trouver.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.external_id, p.manufacturer_reference, p.police_id, p.vin, p.type_mine, p.brand_name, p.category_name,
                    p.price, p.warranty, p.vehicle_year, p.mileage, p.photos, p.vignette, p.color_name, p.description
             FROM part p LEFT JOIN global_pre_stock s ON s.external_id = p.external_id
             WHERE p.available = 1 AND p.police_id IS NOT NULL AND p.police_id <> \'\'
               AND p.manufacturer_reference NOT IN (\'\', \'NT\', \'SN\', \'NC\')' . $where . '
             ORDER BY p.police_id, p.external_id',
            $vehicles ? [$vehicles] : [],
            $vehicles ? [Connection::PARAM_STR_ARRAY] : []
        );

        $byVehicle = [];
        foreach ($rows as $row) {
            if ($input->getOption('resend') || !isset($onPortal[$row['external_id']])) {
                $byVehicle[$row['police_id']][] = $row;
            }
        }
        $byVehicle = array_slice($byVehicle, 0, (int) $input->getOption('limit'), true);
        $output->writeln(sprintf('%d véhicules à traiter.', count($byVehicle)));

        $stats = ['published' => 0, 'rejected' => 0, 'no_vehicle' => 0, 'no_reference' => 0, 'low_price' => 0];
        foreach ($byVehicle as $police => $parts) {
            try {
                $states = $this->publishVehicle((string) $police, $parts, $dryRun);
            } catch (\Throwable $e) {
                // Erreur globale (ex. marque refusée) : on passe au véhicule suivant.
                $this->logger->error($e->getMessage(), ['police_id' => $police]);
                $output->writeln(sprintf('<error>Véhicule %s : %s</error>', $police, $e->getMessage()));
                $states = array_map(static fn ($p) => ['status' => 'no_reference', 'message' => $e->getMessage()], array_column($parts, null, 'external_id'));
            }

            foreach ($states as $id => $state) {
                $stats[$state['status']]++;
                if (!$dryRun) {
                    $this->save((int) $id, $state);
                }
            }
            $output->writeln(sprintf('Véhicule %s : %s', $police, implode(', ', array_map(
                static fn ($s) => $s . '=' . count(array_filter($states, static fn ($st) => $st['status'] === $s)),
                array_unique(array_column($states, 'status'))
            ))));
        }

        $output->writeln('<info>' . json_encode($stats) . ($dryRun ? ' (dry-run : rien publié)' : '') . '</info>');
        $this->logger->info('[GlobalPre] Publication stock', $stats + ['dry_run' => $dryRun]);
    }

    /**
     * @return array<int,array{status:string, message?:string, pre?:string, vehicle?:string}> par external_id
     */
    private function publishVehicle(string $police, array $parts, bool $dryRun): array
    {
        $first = $parts[0];
        $states = [];

        $vehicleId = $this->pre->identifyVehicle($first['vin'] ?: null, $first['type_mine'] ?: null);
        if (!$vehicleId) {
            foreach ($parts as $p) {
                $states[$p['external_id']] = ['status' => 'no_vehicle'];
            }
            return $states;
        }

        $oes = [];
        foreach ($parts as $p) {
            foreach (GlobalPreStockService::oeCandidates((string) $p['manufacturer_reference'], (string) $p['brand_name']) as $oe) {
                $oes[$oe] = true;
            }
        }
        $preRefs = $oes && trim((string) $first['brand_name']) !== ''
            ? $this->pre->findPreReferences((string) $first['brand_name'], $police, array_keys($oes))
            : [];

        $toSend = [];
        foreach ($parts as $p) {
            $id = $p['external_id'];
            $pre = null;
            foreach (GlobalPreStockService::oeCandidates((string) $p['manufacturer_reference'], (string) $p['brand_name']) as $oe) {
                $pre ??= $preRefs[$oe] ?? null;
            }
            $price = $this->priceHt($p['price']);

            if (!$pre) {
                $states[$id] = ['status' => 'no_reference', 'vehicle' => $vehicleId];
            } elseif ($price < self::MIN_PRICE) {
                $states[$id] = ['status' => 'low_price', 'pre' => $pre, 'vehicle' => $vehicleId];
            } else {
                $states[$id] = ['status' => 'published', 'pre' => $pre, 'vehicle' => $vehicleId];
                $color = @unserialize((string) $p['color_name'], ['allowed_classes' => false]);
                $toSend[] = [
                    'dms' => (string) $id,
                    'pre' => $pre,
                    'vehicle' => $vehicleId,
                    'quantity' => 1,
                    'label' => (string) $p['category_name'],
                    'price' => $price,
                    'warranty' => (int) $p['warranty'],
                    'year' => $p['vehicle_year'] ? (int) $p['vehicle_year'] : null,
                    'police' => $police,
                    'mileage' => (int) $p['mileage'],
                    'photos' => $this->photos($p['photos'], $p['vignette']),
                    'color' => is_array($color) ? (string) ($color['Name'] ?? '') : '',
                    'comment' => (string) $p['description'],
                ];
            }
        }

        if ($toSend && !$dryRun) {
            $results = $this->pre->updateStock($toSend);
            foreach ($toSend as $part) {
                $result = $results[$part['dms']] ?? ['ok' => false, 'message' => 'Pas de retour du portail'];
                if (!$result['ok']) {
                    $states[(int) $part['dms']]['status'] = 'rejected';
                }
                $states[(int) $part['dms']]['message'] = $result['message'];
            }
        }

        return $states;
    }

    private function save(int $externalId, array $state): void
    {
        $this->connection->executeStatement(
            'INSERT INTO global_pre_stock (external_id, pre_reference, pre_vehicle_id, status, message, updated_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE pre_reference = VALUES(pre_reference), pre_vehicle_id = VALUES(pre_vehicle_id),
                status = VALUES(status), message = VALUES(message), updated_at = NOW()',
            [$externalId, $state['pre'] ?? null, $state['vehicle'] ?? null, $state['status'], isset($state['message']) ? mb_substr($state['message'], 0, 255) : null]
        );
    }

    /** Prix HT = OriginPrice du champ sérialisé "price" (comme l'export Appropo). */
    private function priceHt(?string $serialized): float
    {
        $price = $serialized ? @unserialize($serialized, ['allowed_classes' => false]) : null;

        return is_array($price) ? round((float) ($price['OriginPrice'] ?? 0), 2) : 0.0;
    }

    /**
     * Photos de la pièce d'abord, puis au plus 2 photos du véhicule (Opisto mélange les deux,
     * Global PRE a demandé de privilégier la pièce).
     *
     * @return string[]
     */
    private function photos(?string $serialized, ?string $vignette): array
    {
        $photos = $serialized ? @unserialize($serialized, ['allowed_classes' => false]) : null;
        $urls = array_values(array_filter(array_map('trim', is_array($photos) ? $photos : [])));
        $isVehicle = static fn (string $url) => str_contains($url, '/vhu_photo/') || str_contains($url, '/Vehicule-');

        $urls = array_merge(
            array_filter($urls, static fn ($u) => !$isVehicle($u)),
            array_slice(array_values(array_filter($urls, $isVehicle)), 0, self::MAX_VEHICLE_PHOTOS)
        );

        return $urls ?: array_filter([trim((string) $vignette)]);
    }
}
