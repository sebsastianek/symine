<?php

declare(strict_types=1);

namespace App\Tests\Admin;

/**
 * groups#show finds the group among those the user can see (Group.visible.find, groups_controller.rb): a group
 * that is no member of a project he can see does not exist for a user whose roles only show those members.
 */
final class GroupVisibilityTest extends AdminWebTestCase
{
    private int $board;

    protected function setUp(): void
    {
        parent::setUp();
        $conn = $this->em->getConnection();
        // a group with anna, member of no project
        $conn->executeStatement("INSERT INTO users (login, lastname, admin, status, created_on, updated_on, type) VALUES ('', 'Board of directors', 0, 1, datetime('now'), datetime('now'), 'Group')");
        $this->board = (int) $conn->fetchOne('SELECT MAX(id) FROM users');
        $conn->executeStatement('INSERT INTO groups_users (group_id, user_id) VALUES (?, 9)', [$this->board]);
    }

    public function testShowIsLimitedToTheVisibleGroups(): void
    {
        // dlopper's role (Developer) shows the members of the projects he can see
        $this->loginAs('dlopper');
        $this->get('/groups/'.$this->board);
        $this->assertStatus(404);
        $this->get('/groups/10');
        $this->assertStatus(200, 'Developers is a member of ecommerce');
        $this->client->getCookieJar()->clear();
        $response = $this->api('GET', '/groups/'.$this->board.'.json?include=users', null, 'dlopper', 'password123');
        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('Anna', (string) $response->getContent());

        // anonymous
        $this->client->getCookieJar()->clear();
        $this->get('/groups/'.$this->board);
        $this->assertStatus(404);

        // jsmith's role (Manager) shows all users and groups, admins see every group
        $this->loginAs('jsmith');
        $this->get('/groups/'.$this->board);
        $this->assertStatus(200);
        $this->client->getCookieJar()->clear();
        $users = json_decode((string) $this->api('GET', '/groups/'.$this->board.'.json?include=users')->getContent(), true)['group']['users'] ?? null;
        self::assertSame([['id' => 9, 'name' => 'Anna Müller']], $users);
    }
}
