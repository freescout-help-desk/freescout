<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\User;
use Tests\TestCase;

class ConversationRelationLoadingTest extends TestCase
{
    public function testLoadsMatchingRelationsWithoutChangingUnmatchedConversations()
    {
        foreach ([
            'user' => [User::class, 'loadUsers'],
            'customer' => [Customer::class, 'loadCustomers'],
            'mailbox' => [Mailbox::class, 'loadMailboxes'],
        ] as $relation => $configuration) {
            list($model, $loader) = $configuration;
            $first = factory($model)->create();
            $second = factory($model)->create();
            $foreign_key = $relation.'_id';

            $conversations = collect([
                new Conversation([$foreign_key => $second->id]),
                new Conversation([$foreign_key => (string)$first->id]),
                new Conversation([$foreign_key => $first->id]),
                new Conversation([$foreign_key => -1]),
                new Conversation([$foreign_key => null]),
                new Conversation([$foreign_key => 0]),
            ]);

            Conversation::$loader($conversations);

            $this->assertEquals($second->id, $conversations[0]->getAttributes()[$relation]->id);
            $this->assertEquals($first->id, $conversations[1]->getAttributes()[$relation]->id);
            $this->assertSame(
                $conversations[1]->getAttributes()[$relation],
                $conversations[2]->getAttributes()[$relation]
            );
            foreach ([3, 4, 5] as $index) {
                $this->assertArrayNotHasKey($relation, $conversations[$index]->getAttributes());
            }
        }
    }
}
