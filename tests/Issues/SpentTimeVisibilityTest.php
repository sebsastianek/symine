<?php

declare(strict_types=1);

namespace App\Tests\Issues;

/**
 * The time logs visibility of the roles ("own": a user sees his own time entries only) on the issue page: the
 * "Spent time" tab (@issue.time_entries.visible) and the spent hours (Issue.load_visible_spent_hours and
 * load_visible_total_spent_hours), as on /time_entries and in the API.
 */
final class SpentTimeVisibilityTest extends IssuesWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $conn = $this->em->getConnection();
        // #13 has 2.5 h of dlopper (time entry #1); jsmith logs 4 h on it and 3 h on #15, a subtask of #14
        foreach ([[13, 4.0, 'Secret review of jsmith'], [15, 3.0, 'Subtask work of jsmith']] as [$issue, $hours, $comment]) {
            $conn->executeStatement("INSERT INTO time_entries (hours, comments, spent_on, tyear, tmonth, tweek, created_on, updated_on, project_id, user_id, issue_id, activity_id, author_id)
                VALUES (?, ?, '2026-11-07', 2026, 11, 45, datetime('now'), datetime('now'), 1, 5, ?, 8, 5)", [$hours, $comment, $issue]);
        }
        $conn->executeStatement("INSERT INTO time_entries (hours, comments, spent_on, tyear, tmonth, tweek, created_on, updated_on, project_id, user_id, issue_id, activity_id, author_id)
            VALUES (1.0, 'Parent work of dlopper', '2026-11-07', 2026, 11, 45, datetime('now'), datetime('now'), 1, 6, 14, 8, 6)");
        // developers (dlopper in ecommerce) see their own time entries only
        $conn->executeStatement("UPDATE roles SET time_entries_visibility = 'own' WHERE name = 'Developer'");
    }

    public function testTheSpentTimeTabListsTheVisibleTimeEntriesOnly(): void
    {
        $this->login('dlopper');
        $tab = $this->get('/issues/13/tab/time_entries', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(200, $this->code());
        self::assertStringContainsString('Investigation', $tab);
        self::assertStringNotContainsString('Secret review of jsmith', $tab);

        $page = $this->get('/issues/13?tab=time_entries');
        self::assertStringContainsString('Investigation', $page);
        self::assertStringNotContainsString('Secret review of jsmith', $page);

        // the manager sees every time entry
        $this->login('jsmith');
        self::assertStringContainsString('Secret review of jsmith', $this->get('/issues/13/tab/time_entries', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));
    }

    public function testTheSpentHoursOfTheIssueAreTheVisibleOnes(): void
    {
        $this->login('dlopper');
        $crawler = $this->client->request('GET', '/issues/13');
        self::assertSame('2:30 h', trim($crawler->filter('.spent-time .value')->text()));
        // the parent: his hour on #14, not jsmith's 3 h on the subtask
        $crawler = $this->client->request('GET', '/issues/14');
        self::assertSame('1:00 h', trim($crawler->filter('.spent-time .value')->text()));
        // no visible time on #15: no spent time, no tab
        $crawler = $this->client->request('GET', '/issues/15');
        self::assertCount(0, $crawler->filter('.spent-time'));
        self::assertCount(0, $crawler->filter('#tab-time_entries'));

        $this->login('jsmith');
        $crawler = $this->client->request('GET', '/issues/13');
        self::assertSame('6:30 h', trim($crawler->filter('.spent-time .value')->text()));
        $crawler = $this->client->request('GET', '/issues/14');
        self::assertStringContainsString('4:00 h', $crawler->filter('.spent-time .value')->text());
    }
}
