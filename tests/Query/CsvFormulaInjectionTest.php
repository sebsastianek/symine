<?php

declare(strict_types=1);

namespace App\Tests\Query;

use App\Entity\User;
use App\Service\CsvExport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * CSV exports neutralize the cells a spreadsheet would evaluate as formulas (CSV injection). A deliberate
 * deviation from Redmine::Export::CSV, which writes the values as they are.
 */
final class CsvFormulaInjectionTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $dir = \dirname(__DIR__, 2);
        copy($dir.'/tests/fixtures/symine-seeded.db', $dir.'/var/test'.($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN') ?: '').'.db');
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testFormulaCellsArePrefixedWithAQuote(): void
    {
        foreach (['=1+1', '+1+1', '@SUM(A1)', "\tcmd", "\rcmd", '-1+1', '-', '-x', "-2\n"] as $value) {
            self::assertSame("'".$value, CsvExport::neutralize($value), json_encode($value));
        }
        // plain numbers stay numbers, negative ones included, and other text is unchanged
        foreach (['', '-1', '-1.5', '-1,50', '-1.234,56', '12', 'a=b', ' =1', 'Bug'] as $value) {
            self::assertSame($value, CsvExport::neutralize($value), json_encode($value));
        }

        $csv = static::getContainer()->get(CsvExport::class)->generate([['=HYPERLINK("http://x")', -1.5, -2, '-3', null, '']], ',', 'UTF-8');
        self::assertSame("\xEF\xBB\xBF\"'=HYPERLINK(\"\"http://x\"\")\",-1.50,-2,-3,,\"\"\n", $csv);
    }

    public function testIssueAndProjectExportsAreNeutralized(): void
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement("UPDATE issues SET subject = '=cmd|'' /C calc''!A0' WHERE id = 13");
        $conn->executeStatement("UPDATE projects SET name = '@SUM(1+1)' WHERE id = 1");
        $this->client->loginUser($this->em->getRepository(User::class)->findOneBy(['login' => 'jsmith']), 'main');

        $this->client->request('GET', '/issues.csv?set_filter=1&f[]=status_id&op[status_id]=*&c[]=project&c[]=subject&encoding=UTF-8');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("13,'@SUM(1+1),'=cmd|' /C calc'!A0", $csv);

        $this->client->request('GET', '/projects.csv?encoding=UTF-8');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString("'@SUM(1+1)", (string) $this->client->getResponse()->getContent());
    }
}
