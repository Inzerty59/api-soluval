<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Stats des commandes marketplaces pour l'ERP (Dolibarr), lues dans var/log/orders-*.log
 * (lignes « [Orders] Commande enregistrée »). Protégé par l'en-tête X-Api-Key.
 */
class OrderStatsController extends AbstractController
{
    private const FORMATS = ['day' => 'Y-m-d', 'week' => 'o-\WW', 'month' => 'Y-m', 'year' => 'Y'];

    public function __construct(
        #[Autowire(env: 'ORDERS_STATS_API_KEY')] private string $apiKey,
        #[Autowire('%kernel.logs_dir%')] private string $logsDir,
    ) {
    }

    #[Route('/api/orders/stats', name: 'api_orders_stats', methods: ['GET'])]
    public function stats(Request $request): JsonResponse
    {
        if ($this->apiKey === '' || !hash_equals($this->apiKey, (string) $request->headers->get('X-Api-Key'))) {
            return new JsonResponse(['error' => 'Unauthorized'], 401);
        }

        $group = $request->query->get('group', 'month');
        if (!isset(self::FORMATS[$group])) {
            return new JsonResponse(['error' => 'group doit valoir day, week, month ou year'], 400);
        }
        $from = $request->query->get('from', '2000-01-01');
        $to = $request->query->get('to', '2999-12-31');
        $tz = new \DateTimeZone('Europe/Paris');

        $rows = [];
        foreach (glob($this->logsDir . '/orders-*.log') as $file) {
            // ponytail: relit les fichiers à chaque appel, passer par une table si le volume devient gênant
            $day = substr(basename($file), 7, 10);
            if ($day < $from || $day > $to) {
                continue;
            }
            foreach (file($file) as $line) {
                if (!str_contains($line, '[Orders] Commande enregistr')) {
                    continue;
                }
                $log = json_decode($line, true);
                $date = (new \DateTimeImmutable($log['datetime']))->setTimezone($tz);
                $key = $date->format(self::FORMATS[$group]) . '|' . $log['context']['source'];
                $rows[$key] ??= ['period' => $date->format(self::FORMATS[$group]), 'source' => $log['context']['source'], 'count' => 0, 'amount' => 0.0];
                $rows[$key]['count']++;
                $rows[$key]['amount'] += (float) $log['context']['amount'];
            }
        }
        ksort($rows);

        return new JsonResponse(array_map(fn ($r) => ['amount' => round($r['amount'], 2)] + $r, array_values($rows)));
    }
}
