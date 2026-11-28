<?php

declare(strict_types=1);

namespace App\Tests\Issues;

/**
 * Who may manage watchers of objects of several projects (WatchersController#find_project + authorize with
 * @projects: the permission on every project), and which users are offered (Principal.assignable_watchers, which
 * keeps the users the current user can see).
 */
final class WatcherAuthorizationTest extends IssuesWebTestCase
{
    private const string TWO_PROJECTS = 'object_type=issue&object_id%5B%5D=13&object_id%5B%5D=17';

    protected function setUp(): void
    {
        parent::setUp();
        $conn = $this->em->getConnection();
        // #13 is in ecommerce, #17 in its public subproject checkout: both visible to everybody
        $conn->executeStatement('UPDATE issues SET is_private = 0 WHERE id = 17');
        // developers (dlopper in ecommerce) may add watchers; dlopper is no member of checkout
        $permissions = json_decode((string) $conn->fetchOne("SELECT permissions FROM roles WHERE name = 'Developer'"), true);
        $conn->executeStatement("UPDATE roles SET permissions = ? WHERE name = 'Developer'", [json_encode([...$permissions, 'add_issue_watchers'])]);
    }

    public function testObjectsOfSeveralProjectsNeedThePermissionOnEveryProject(): void
    {
        // anonymous: no permission anywhere, and nothing of the user directory comes out
        $body = $this->get('/watchers/autocomplete_for_mention?'.self::TWO_PROJECTS.'&q=ad');
        self::assertNotSame(200, $this->code());
        self::assertStringNotContainsString('"login":"admin"', $body);
        $this->get('/watchers/autocomplete_for_user?'.self::TWO_PROJECTS.'&q=ad');
        self::assertNotSame(200, $this->code());

        // dlopper may add watchers in ecommerce only
        $this->login('dlopper');
        $this->get('/watchers/autocomplete_for_mention?'.self::TWO_PROJECTS.'&q=ro');
        self::assertSame(403, $this->code());
        $this->get('/watchers/autocomplete_for_user?'.self::TWO_PROJECTS.'&q=ro');
        self::assertSame(403, $this->code());
        $this->xhr('GET', '/watchers/new?'.self::TWO_PROJECTS);
        self::assertSame(403, $this->code());
        $this->xhr('POST', '/watchers/append?'.self::TWO_PROJECTS, ['watcher' => ['user_ids' => ['7']]]);
        self::assertSame(403, $this->code());
        // ... and nowhere when the objects cannot be found
        $this->get('/watchers/autocomplete_for_mention?object_type=issue&object_id=999&q=ro');
        self::assertSame(403, $this->code());
        // the issue of ecommerce alone is fine
        $this->get('/watchers/autocomplete_for_mention?object_type=issue&object_id=13&q=ro');
        self::assertSame(200, $this->code());

        // jsmith manages both projects
        $this->login('jsmith');
        $users = json_decode($this->get('/watchers/autocomplete_for_mention?'.self::TWO_PROJECTS.'&q=ro'), true);
        self::assertSame(200, $this->code());
        self::assertContains('rhill', array_column($users, 'login'));
        $this->xhr('GET', '/watchers/new?'.self::TWO_PROJECTS);
        self::assertSame(200, $this->code());
    }

    public function testOnlyUsersTheUserCanSeeAreOffered(): void
    {
        // dlopper's role shows him the members of the projects he can see: anna and admin are members of none
        $this->login('dlopper');
        $logins = fn (string $q): array => array_column(json_decode($this->get('/watchers/autocomplete_for_mention?object_type=issue&object_id=14&q='.$q), true), 'login');
        self::assertSame([], $logins('anna'));
        self::assertSame([], $logins('admin'));
        self::assertSame(['rhill'], $logins('robert'));
        $html = $this->get('/watchers/autocomplete_for_user?object_type=issue&object_id=14&q=e');
        self::assertStringNotContainsString('Anna', $html);
        self::assertStringNotContainsString('Redmine Admin', $html);
        self::assertStringContainsString('Robert Hill', $html);
        // a user he cannot see is not added either
        $this->xhr('POST', '/watchers', ['object_type' => 'issue', 'object_id' => ['14'], 'watcher' => ['user_ids' => ['9', '7']]]);
        self::assertSame([7], array_map('intval', array_column($this->db("SELECT user_id FROM watchers WHERE watchable_type = 'Issue' AND watchable_id = 14 AND user_id IN (7, 9)"), 'user_id')));

        // jsmith's role (Manager) shows all users
        $this->login('jsmith');
        $users = json_decode($this->get('/watchers/autocomplete_for_mention?object_type=issue&object_id=14&q=anna'), true);
        self::assertSame(['anna'], array_column($users, 'login'));
    }
}
