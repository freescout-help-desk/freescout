<?php

namespace Tests\Unit;

use App\Thread;
use App\User;
use Tests\TestCase;

class ThreadDraftActionTest extends TestCase
{
    /**
     * A draft created without a user can later be edited by an agent.
     */
    public function testEditedDraftWithoutCreator()
    {
        $thread = $this->editedDraft();
        $thread->setRelation('created_by_user_cached', null);

        $this->assertSame('Alex edited a draft', $thread->getActionDescription(1, false));
    }

    /**
     * Keep the creator's name when the user is available.
     */
    public function testEditedDraftWithCreator()
    {
        $thread = $this->editedDraft();
        $creator = new User();
        $creator->first_name = 'Sam';
        $thread->created_by_user_id = 2;
        $thread->setRelation('created_by_user_cached', $creator);

        $this->assertSame("Alex edited Sam's draft", $thread->getActionDescription(1, false));
    }

    private function editedDraft()
    {
        $editor = new User();
        $editor->first_name = 'Alex';
        $thread = new Thread();
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->state = Thread::STATE_DRAFT;
        $thread->edited_by_user_id = 1;
        $thread->setRelation('edited_by_user', $editor);

        return $thread;
    }
}
