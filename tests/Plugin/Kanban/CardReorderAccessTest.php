<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Kanban;

use Symine\Kanban\Card\CardQuery;
use Symine\Kanban\Entity\Board;

/**
 * The manual order of a board is shared by all who see it: it is set by those who may change the card's issue or
 * the board, not by those who can only look at them.
 */
final class CardReorderAccessTest extends KanbanWebTestCase
{
    public function testOnlyThoseWhoMayChangeTheIssueOrTheBoardReorderCards(): void
    {
        $this->enableKanban();
        // rhill (Reporter) sees the board but may change neither its issues nor the board
        $role = $this->em->getRepository(\App\Entity\Role::class)->findOneBy(['name' => 'Reporter']);
        $role->setPermissions(array_values(array_diff($role->getPermissions(), ['add_issue_notes'])));
        $this->em->flush();
        $board = $this->board();
        $new = $this->columnFor($board, 1);
        $query = self::getContainer()->get(CardQuery::class);
        $order = fn () => $query->orderedIds($this->em->find(Board::class, $board->id), [1], $this->user('jsmith'));
        self::assertSame([14, 15, 16, 17], $order());

        $this->loginAs('rhill');
        $json = $this->postJson('/kanban/boards/'.$board->id.'/cards/14/move', ['column_id' => $new->id, 'before_id' => 16]);
        self::assertSame([14, 15, 16, 17], $order(), 'the order is unchanged');
        $this->assertStatus(403);
        self::assertSame(['You cannot change that on #14'], $json['errors']);
        $crawler = $this->get('/kanban/boards/'.$board->id);
        $this->assertStatus(200);
        self::assertCount(0, $crawler->filter('#kanban-card-14[data-movable]'), 'nothing to drag');

        // dlopper (Developer) may change the issue, not the shared board
        $this->loginAs('dlopper');
        self::assertCount(1, $this->get('/kanban/boards/'.$board->id)->filter('#kanban-card-14[data-movable]'));
        $this->postJson('/kanban/boards/'.$board->id.'/cards/14/move', ['column_id' => $new->id, 'before_id' => 16]);
        $this->assertStatus(200);
        self::assertSame([15, 14, 16, 17], $order());
    }
}
