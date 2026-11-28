<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\IssuePriority;
use App\Entity\ProjectQuery;
use App\Tests\Projects\ProjectsWebTestCase;

/**
 * Names stored by administrators or users (priorities, queries) are text wherever a page puts them: in the
 * interpolations of the "_html" translations (Rails' t() escapes them) and in data-disable-with, whose value
 * rails-ujs writes into the link with innerHTML (QueriesHelper#query_links: CGI.escapeHTML(q.name)).
 */
final class StoredNamesEscapingTest extends ProjectsWebTestCase
{
    public function testHighPriorityNameOfTheNotificationOption(): void
    {
        $priority = $this->em->getRepository(IssuePriority::class)->findOneBy(['name' => 'High']);
        self::assertNotNull($priority);
        $priority->name = '<img src=x onerror=alert(1)>';
        $this->em->flush();

        $this->login('jsmith');
        $html = $this->get('/my/account');
        self::assertStringContainsString('<em>&lt;img src=x onerror=alert(1)&gt;</em>', $html);
        self::assertStringNotContainsString('<img src=x', $html);

        $this->login('admin');
        $html = $this->get('/users/5/edit');
        self::assertStringContainsString('<em>&lt;img src=x onerror=alert(1)&gt;</em>', $html);
        self::assertStringNotContainsString('<img src=x', $html);
    }

    public function testProjectQueryNameOfTheSidebar(): void
    {
        $query = $this->em->find(ProjectQuery::class, 5);
        self::assertNotNull($query);
        $query->name = '<img src=x onerror=alert(1)>';
        $this->em->flush();

        $this->login('jsmith');
        $html = $this->get('/projects');
        self::assertStringContainsString('data-disable-with="&amp;lt;img src=x onerror=alert(1)&amp;gt;"', $html);
        self::assertStringContainsString('>&lt;img src=x onerror=alert(1)&gt;</a>', $html);
    }
}
