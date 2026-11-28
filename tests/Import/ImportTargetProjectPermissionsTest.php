<?php

declare(strict_types=1);

namespace App\Tests\Import;

/**
 * The rights checked by the imports are those of the project each row is saved to: the issue's project for a
 * time entry (TimeEntry#safe_attributes=, time_entry.rb), the mapped project for an issue (IssueImport).
 *
 * Seeded: jsmith is Manager of ecommerce (1) and Developer of internal (2, private, issue #18), so he may
 * log time for other users and import issues in ecommerce only.
 */
final class ImportTargetProjectPermissionsTest extends ImportWebTestCase
{
    public function testTimeEntriesForOtherUsersNeedTheRightInTheProjectOfTheIssue(): void
    {
        // dlopper may log time in internal, where jsmith may only log his own time
        $conn = $this->em->getConnection();
        $conn->executeStatement("INSERT INTO members (user_id, project_id, created_on, mail_notification) VALUES (6, 2, datetime('now'), 0)");
        $conn->executeStatement('INSERT INTO member_roles (member_id, role_id) VALUES (?, 4)', [(int) $conn->lastInsertId()]);
        $this->login('jsmith');

        $csv = "Date,Hours,Activity,Issue,User\n"
            ."2026-01-05,1,Development,#18,dlopper\n"
            ."2026-01-05,2,Development,#18,jsmith\n"
            ."2026-01-05,3,Development,#13,dlopper\n";
        $id = $this->upload('TimeEntryImport', $csv, '1');
        $this->postSettings($id, []);
        $this->postMapping($id, ['project_id' => '1', 'activity' => '2', 'issue_id' => '3', 'user' => '4', 'spent_on' => '0', 'hours' => '1']);
        $this->runImport($id);

        $items = $this->items($id);
        self::assertNull($items[0]['obj_id']);
        self::assertStringContainsString('User is invalid', (string) $items[0]['message']);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM time_entries WHERE user_id = 6 AND project_id = 2'));
        // his own time on the issue, and time for others where he has the right, are imported
        self::assertSame(['user_id' => 5, 'project_id' => 2], array_map('intval', (array) $conn->fetchAssociative('SELECT user_id, project_id FROM time_entries WHERE id = ?', [$items[1]['obj_id']])));
        self::assertSame(['user_id' => 6, 'project_id' => 1], array_map('intval', (array) $conn->fetchAssociative('SELECT user_id, project_id FROM time_entries WHERE id = ?', [$items[2]['obj_id']])));
    }

    public function testIssuesAreNotImportedIntoAProjectWithoutImportRights(): void
    {
        // Reporter of internal: may add issues there, but neither import them nor manage versions or categories
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE member_roles SET role_id = 5 WHERE member_id = (SELECT id FROM members WHERE user_id = 5 AND project_id = 2)');
        $this->login('jsmith');

        $id = $this->upload('IssueImport', "Subject,Target version,Category\nSmuggled,Brand new version,Brand new category\n", '1');
        $this->postSettings($id, []);
        // a crafted mapping: internal is not offered by the form (Project.allowed_to(user, :import_issues))
        $this->postMapping($id, ['project_id' => '2', 'tracker' => 'value:1', 'subject' => '0', 'fixed_version' => '1', 'category' => '2', 'create_versions' => '1', 'create_categories' => '1']);
        $this->runImport($id);

        $items = $this->items($id);
        self::assertNull($items[0]['obj_id']);
        self::assertSame('Project cannot be blank', $items[0]['message']);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM issues WHERE subject = 'Smuggled'"));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM versions WHERE name = 'Brand new version'"));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM issue_categories WHERE name = 'Brand new category'"));
    }

    public function testMissingVersionsAndCategoriesAreCreatedWithTheRightsOfTheImportProject(): void
    {
        // Reporter of ecommerce with the import right: imports issues, but may not manage versions or categories there
        $conn = $this->em->getConnection();
        $perms = json_decode((string) $conn->fetchOne('SELECT permissions FROM roles WHERE id = 5'), true);
        $conn->executeStatement('UPDATE roles SET permissions = ? WHERE id = 5', [json_encode([...$perms, 'import_issues'])]);
        $this->login('rhill');

        $id = $this->upload('IssueImport', "Subject,Target version,Category\nReported,Brand new version,Brand new category\n", '1');
        $this->postSettings($id, []);
        $this->postMapping($id, ['project_id' => '1', 'tracker' => 'value:1', 'subject' => '0', 'fixed_version' => '1', 'category' => '2', 'create_versions' => '1', 'create_categories' => '1']);
        $this->runImport($id);

        $items = $this->items($id);
        $issue = $conn->fetchAssociative('SELECT project_id, fixed_version_id, category_id FROM issues WHERE id = ?', [$items[0]['obj_id']]);
        self::assertSame(['project_id' => 1, 'fixed_version_id' => null, 'category_id' => null], ['project_id' => (int) $issue['project_id'], 'fixed_version_id' => $issue['fixed_version_id'], 'category_id' => $issue['category_id']]);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM versions WHERE name = 'Brand new version'"));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM issue_categories WHERE name = 'Brand new category'"));
    }
}
