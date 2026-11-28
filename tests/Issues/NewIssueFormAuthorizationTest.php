<?php

declare(strict_types=1);

namespace App\Tests\Issues;

/** The refresh of the new issue form (issues#new as new.js) needs add_issues or copy_issues, as the form does. */
final class NewIssueFormAuthorizationTest extends IssuesWebTestCase
{
    public function testFormRefreshNeedsThePermissionToAddIssues(): void
    {
        // the anonymous role may see the issues of ecommerce, not add any: asked to log in (deny_access, 401 for
        // an XHR) as for the form itself, rather than told that no tracker allows it
        $js = $this->xhr('POST', '/projects/ecommerce/issues/new.js', ['issue' => ['tracker_id' => '2', 'subject' => 'x'], 'form_update_triggered_by' => 'issue_tracker_id']);
        self::assertSame(401, $this->code());
        self::assertStringNotContainsString('issue_tracker_id', $js);
        $this->get('/projects/ecommerce/issues/new');
        self::assertSame(302, $this->code());
        self::assertStringStartsWith('/login', (string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_PATH));

        $this->login('rhill');
        $js = $this->xhr('POST', '/projects/ecommerce/issues/new.js', ['issue' => ['tracker_id' => '2', 'subject' => 'x'], 'form_update_triggered_by' => 'issue_tracker_id']);
        self::assertSame(200, $this->code());
        self::assertStringContainsString('issue_tracker_id', $js);
    }
}
