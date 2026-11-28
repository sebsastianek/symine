<?php

declare(strict_types=1);

namespace App\Tests\Content;

/**
 * Wiki actions reaching another project's wiki: the parent page options of the rename form (only wikis the user
 * may move pages to, WikiPage#safe_attributes=) and the actions changing a page found by an old title that moved
 * to another wiki (find_existing_page sends to the page's present URL, where its project's permissions apply).
 */
final class WikiAuthorizationTest extends ContentWebTestCase
{
    private function grant(string $role, string ...$permissions): void
    {
        $conn = $this->em->getConnection();
        $current = json_decode((string) $conn->fetchOne('SELECT permissions FROM roles WHERE name = ?', [$role]), true);
        $conn->executeStatement('UPDATE roles SET permissions = ? WHERE name = ?', [json_encode(array_values(array_unique([...$current, ...$permissions]))), $role]);
    }

    private function parentOptions(int $wikiId): string
    {
        $this->client->request('GET', '/projects/ecommerce/wiki/Checkout_flow/rename?wiki_page%5Bwiki_id%5D='.$wikiId, [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(200, $this->httpStatus());

        return (string) $this->client->getResponse()->getContent();
    }

    public function testRenameFormListsThePagesOfWikisThePageCanMoveToOnly(): void
    {
        $conn = $this->em->getConnection();
        // a page of the private project "internal" (wiki #2) and of the archived project "legacy"
        $conn->executeStatement("INSERT INTO wiki_pages (wiki_id, title, created_on, protected) VALUES (2, 'Internal_salaries', datetime('now'), 0)");
        $conn->executeStatement("INSERT INTO wikis (project_id, start_page, status) VALUES (4, 'Wiki', 1)");
        $legacy = (int) $conn->fetchOne('SELECT MAX(id) FROM wikis');
        $conn->executeStatement("INSERT INTO wiki_pages (wiki_id, title, created_on, protected) VALUES (?, 'Legacy_secrets', datetime('now'), 0)", [$legacy]);
        // developers may rename pages: dlopper in ecommerce, jsmith also in internal
        $this->grant('Developer', 'rename_wiki_pages');

        $this->login('dlopper');
        $html = $this->parentOptions(2);
        self::assertStringNotContainsString('Internal salaries', $html, 'dlopper is no member of internal');
        self::assertStringContainsString('value=\"1\">Wiki', $html, 'the options of the wiki of the page instead');

        $this->login('jsmith');
        self::assertStringContainsString('Internal salaries', $this->parentOptions(2));

        $this->login('admin');
        $html = $this->parentOptions($legacy);
        self::assertStringNotContainsString('Legacy secrets', $html, 'no page moves to an archived project');
        self::assertStringContainsString('value=\"1\">Wiki', $html);
    }

    public function testPagesThatMovedToAnotherWikiAreNotChangedThroughTheOldTitle(): void
    {
        $conn = $this->em->getConnection();
        // Checkout_flow moved from ecommerce to the private project "internal": the old title redirects
        $conn->executeStatement('UPDATE wiki_pages SET wiki_id = 2, parent_id = NULL WHERE id = 2');
        $conn->executeStatement("INSERT INTO wiki_redirects (wiki_id, title, redirects_to, created_on, redirects_to_wiki_id) VALUES (1, 'Checkout_flow', 'Checkout_flow', datetime('now'), 2)");
        // dlopper (developer in ecommerce, no member of internal) may edit, delete and protect pages of ecommerce
        $this->grant('Developer', 'protect_wiki_pages');
        $this->login('dlopper');
        $url = '/projects/ecommerce/wiki/Checkout_flow';

        self::assertSame(404, $this->submit($url.'/protect', ['protected' => '1']));
        self::assertSame(404, $this->submit($url, ['_method' => 'PUT', 'content' => ['text' => 'Overwritten', 'version' => '2']]));
        self::assertSame(404, $this->submit($url.'/add_attachment'));
        self::assertSame(404, $this->submit($url.'/1', ['_method' => 'DELETE']));
        self::assertSame(404, $this->submit($url, ['_method' => 'DELETE', 'todo' => 'nullify']));

        $page = $conn->fetchAssociative('SELECT wiki_id, protected FROM wiki_pages WHERE id = 2');
        self::assertSame(['wiki_id' => 2, 'protected' => 0], array_map('intval', $page));
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM wiki_content_versions WHERE page_id = 2'));
        self::assertStringNotContainsString('Overwritten', (string) $conn->fetchOne('SELECT text FROM wiki_contents WHERE page_id = 2'));

        // a page renamed inside the wiki is still found by its old title
        $conn->executeStatement("INSERT INTO wiki_redirects (wiki_id, title, redirects_to, created_on, redirects_to_wiki_id) VALUES (1, 'Home', 'Wiki', datetime('now'), 1)");
        self::assertSame(302, $this->submit('/projects/ecommerce/wiki/Home/protect', ['protected' => '1']));
        self::assertSame(1, (int) $conn->fetchOne('SELECT protected FROM wiki_pages WHERE id = 1'));
    }
}
