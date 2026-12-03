<?php

namespace App\Tests\GlobalPre;

use App\Service\GlobalPre\GlobalPreStockService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GlobalPreStockServiceTest extends TestCase
{
    private array $bodies = [];

    private function service(string $response): GlobalPreStockService
    {
        $client = new MockHttpClient(function ($method, $url, $options) use ($response) {
            $this->bodies[] = $options['body'];
            return new MockResponse($response);
        });

        return new GlobalPreStockService($client, 'https://pp/xat2v2', 's3611', 'dms', 'user', '123');
    }

    public function testFindPreReferencesMapsPartnerRefToPre(): void
    {
        $response = '<xat2 xmlns="http://xat2.etai.fr" version="2.0"><shuttle><part-list>'
            . '<part><reference-list><classification source="pre" ref="103106206252"/><classification source="oe" ref="46816613"/><classification source="partner" ref="46816613"/></reference-list></part>'
            . '<part><reference-list><classification source="pre" ref="192104000008"/><classification source="oe" ref="NEW"/><classification source="old" ref="5520"/><classification source="partner" ref="NEW"/></reference-list></part>'
            . '</part-list></shuttle></xat2>';

        $found = $this->service($response)->findPreReferences('Alfa Romeo', 'A30250', ['46816613', '5520']);

        $this->assertSame(['46816613' => '103106206252', '5520' => '192104000008'], $found);
        $sent = simplexml_load_string($this->bodies[0]);
        $this->assertNotFalse($sent);
        $this->assertStringContainsString('<option>byOeAndMake</option>', $this->bodies[0]);
        $this->assertStringContainsString('<classification ref="ALFA-ROMEO"/>', $this->bodies[0]);
        $this->assertStringContainsString('source="partner">A30250</classification>', $this->bodies[0]);
        $this->assertStringContainsString('<application-id>s3611</application-id>', $this->bodies[0]);
    }

    public function testUpdateStockBuildsValidXmlAndReadsAcks(): void
    {
        $response = '<xat2 xmlns="http://xat2.etai.fr" version="2.0"><message-list><message><message-category>ack</message-category><user-description>complete</user-description></message></message-list>'
            . '<shuttle><transport><message-list>'
            . '<message><message-category>ack</message-category><user-description ref="addOrUpdateStock">ok</user-description><classification-list><classification ref="1" source="dms"/></classification-list></message>'
            . '<message><message-category>error</message-category><user-description ref="removeStock">absente</user-description><classification-list><classification ref="2" source="dms"/></classification-list></message>'
            . '</message-list></transport></shuttle></xat2>';

        $results = $this->service($response)->updateStock([
            ['dms' => '1', 'pre' => '333302000001', 'vehicle' => '2542', 'quantity' => 1, 'label' => 'Porte & co <AV>', 'price' => 22.091,
             'warranty' => 12, 'year' => 2008, 'police' => 'A30250', 'mileage' => 30000, 'photos' => ['http://x/1.jpg'], 'color' => 'GRIS', 'comment' => 'RAS'],
            ['dms' => '2', 'pre' => '515105064471', 'vehicle' => '2542', 'quantity' => 0],
        ]);

        $this->assertSame(['1' => ['ok' => true, 'message' => 'ok'], '2' => ['ok' => false, 'message' => 'absente']], $results);
        $sent = simplexml_load_string($this->bodies[0]);
        $this->assertNotFalse($sent);
        $sent->registerXPathNamespace('x', 'http://xat2.etai.fr');
        $this->assertCount(1, $sent->xpath('//x:vehicle'), 'un seul véhicule pour deux pièces du même véhicule');
        $this->assertSame('22.09', (string) $sent->xpath('//x:value[@value-type="exclTaxes"]/x:amount')[0]);
        $this->assertSame('Porte & co <AV>', (string) $sent->xpath('//x:short-label')[0]);
        $this->assertSame('0', (string) $sent->xpath('//x:part[2]/x:quantity/x:amount')[0]);
    }

    public function testGlobalErrorThrows(): void
    {
        $this->expectExceptionMessage('ApplicationID');
        $this->service('<xat2 xmlns="http://xat2.etai.fr"><message-list><message><message-category>error</message-category><user-description>Le \'ApplicationID\' n\'est pas celui du logiciel</user-description></message></message-list></xat2>')->listStock();
    }

    public function testListStockAndIdentify(): void
    {
        $ids = $this->service('<xat2 xmlns="http://xat2.etai.fr"><shuttle><part-list><part><breakdown-list><classification dictionary="ETAI:breakdown" ref="ids"/></breakdown-list><classification-list><classification source="dms" ref="1"/><classification source="dms" ref="2"/></classification-list></part></part-list></shuttle></xat2>')->listStock();
        $this->assertSame(['1', '2'], $ids);

        $id = $this->service('<xat2 xmlns="http://xat2.etai.fr"><shuttle><vehicle-list><vehicle source="etai"><identification-list><identification source="pre"><classification-list><classification ref="1234567"/></classification-list></identification></identification-list></vehicle></vehicle-list></shuttle></xat2>')->identifyVehicle('VF7LCKFUC', null);
        $this->assertSame('1234567', $id);
        $this->assertStringContainsString('ref="vin">VF7LCKFUC<', end($this->bodies));
    }

    public function testOeCandidatesAddEtaiFormats(): void
    {
        $this->assertSame(['A1248260043'], GlobalPreStockService::oeCandidates('124 826 00 43', 'Mercedes'));
        $this->assertSame(['A1248260043'], GlobalPreStockService::oeCandidates('A1248260043', 'MERCEDES'));
        $this->assertSame(['1248260043'], GlobalPreStockService::oeCandidates('1248260043', 'RENAULT'));
        $this->assertSame(['3565063J00000', '3565063J00'], GlobalPreStockService::oeCandidates('3565063J00', 'SUZUKI'));
        $this->assertSame(['3743052R015PK'], GlobalPreStockService::oeCandidates('3743052R015PK', 'SUZUKI'));
        $this->assertSame(['5208K8', '00005208K8'], GlobalPreStockService::oeCandidates('5208-K8', 'Peugeot'));
        $this->assertSame(['00005208K8'], GlobalPreStockService::oeCandidates('00005208K8', 'CITROEN'));
        $this->assertSame([], GlobalPreStockService::oeCandidates('', 'MERCEDES'));
    }
}
