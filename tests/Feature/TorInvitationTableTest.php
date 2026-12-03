<?php

namespace Tests\Feature;

use App\Models\Organisation;
use App\Models\TorFlow;
use App\Models\TorInvitation;
use App\Services\Tor\TorInvitationTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class TorInvitationTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_paginates_sorts_custom_values_and_validates_columns(): void
    {
        $organisation = Organisation::create(['name' => 'Table test', 'slug' => 'table-test', 'status' => 'active']);
        $flow = TorFlow::create(['organisation_id' => $organisation->id, 'title' => 'Table TOR', 'status' => 'active', 'content_html' => '<p>Terms.</p>', 'invitation_columns' => [['handle' => 'state', 'label' => 'State', 'type' => 'text']]]);
        for ($index = 0; $index < 51; $index++) {
            TorInvitation::create(['tor_flow_id' => $flow->id, 'email' => sprintf('signer%02d@example.test', $index), 'expected_name' => 'Signer '.$index, 'token' => str_pad((string) $index, 80, 'x'), 'invitation_values' => ['state' => sprintf('State %02d', $index)]]);
        }
        $table = app(TorInvitationTable::class);
        $request = Request::create('/', 'GET', ['sort' => 'invite_state', 'direction' => 'asc', 'columns' => ['email', 'invite_state', 'invalid']]);
        $data = $table->data($flow, $request);
        $this->assertSame(51, $data['invitations']->total());
        $this->assertCount(50, $data['invitations']);
        $this->assertSame(['email', 'invite_state'], $data['visible']);
        $this->assertSame('signer00@example.test', $data['invitations']->first()->email);
        $this->assertSame('State 00', $table->value($data['invitations']->first(), $data['columns']['invite_state']));
        $descending = $table->data($flow, Request::create('/', 'GET', ['sort' => 'invite_state', 'direction' => 'desc']));
        $this->assertSame('signer50@example.test', $descending['invitations']->first()->email);
        $fallback = $table->data($flow, Request::create('/', 'GET', ['sort' => 'invalid', 'columns' => ['invalid']]));
        $this->assertSame('created_at', $fallback['sort']);
        $this->assertSame(['email'], $fallback['visible']);
        $signed = $flow->invitations()->where('email', 'signer50@example.test')->firstOrFail();
        $signed->update(['status' => 'signed']);
        $completedFirst = $table->data($flow, Request::create('/', 'GET', ['sort' => 'action', 'direction' => 'desc']));
        $this->assertSame($signed->id, $completedFirst['invitations']->first()->id);
        $resendFirst = $table->data($flow, Request::create('/', 'GET', ['sort' => 'action', 'direction' => 'asc']));
        $this->assertNotSame($signed->id, $resendFirst['invitations']->first()->id);
    }
}
