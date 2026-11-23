<?php

namespace Tests\Feature\WhatsApp;

use App\Models\UserType;
use App\Models\WhatsAppConversation;
use Tests\Support\OperationsWhatsAppTestCase;

class OperationsInboxAccessTest extends OperationsWhatsAppTestCase
{
    public function test_sales_employee_sees_only_assigned_sales_chat(): void
    {
        $sales = $this->createTestUser(UserType::SALES_EXECUTIVE, 'QA Sales Employee');
        $colleague = $this->createTestUser(UserType::SALES_EXECUTIVE, 'QA Sales Colleague');
        $own = $this->createTestConversation('9876543233', 'sales');
        $own->update(['assigned_user_id' => $sales->id]);
        $other = $this->createTestConversation('9876543234', 'sales');
        $other->update(['assigned_user_id' => $colleague->id]);
        $operations = $this->createTestConversation('9876543233', 'operations');

        $this->actingAs($sales)->get(route('admin.whatsapp.index'))->assertOk();
        $this->getJson(route('admin.whatsapp.conversations'))->assertOk()
            ->assertJsonPath('data.0.id', $own->id)->assertJsonCount(1, 'data');
        $this->getJson(route('admin.whatsapp.messages', $own))->assertOk();
        $this->getJson(route('admin.whatsapp.messages', $other))->assertForbidden();
        $this->getJson(route('admin.whatsapp.messages', $operations))->assertForbidden();
        $this->getJson(route('admin.operations-whatsapp.messages', $operations))->assertForbidden();
    }

    public function test_two_operations_employees_see_same_shared_chats(): void
    {
        $employeeA = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Employee A'
        );

        $employeeB = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Employee B'
        );

        $conversation = $this->createTestConversation(
            '9876543211'
        );

        $this->actingAs($employeeA)
            ->getJson(route('admin.operations-whatsapp.conversations'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id);

        $this->actingAs($employeeB)
            ->getJson(route('admin.operations-whatsapp.conversations'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id);
    }

    public function test_sales_employee_cannot_open_operations_inbox(): void
    {
        $sales = $this->createTestUser(
            UserType::SALES_EXECUTIVE,
            'Sales Employee'
        );

        $this->actingAs($sales)
            ->getJson(route('admin.operations-whatsapp.conversations'))
            ->assertForbidden();
    }

    public function test_operations_employee_cannot_open_sales_inbox(): void
    {
        $operations = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Employee'
        );

        $this->actingAs($operations)
            ->getJson(route('admin.whatsapp.conversations'))
            ->assertForbidden();
    }

    public function test_operations_inbox_does_not_show_sales_conversation(): void
    {
        $operations = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Employee'
        );

        $salesConversation = $this->createTestConversation(
            '9876543212',
            'sales'
        );

        $operationsConversation = $this->createTestConversation(
            '9876543213',
            'operations'
        );

        $response = $this->actingAs($operations)
            ->getJson(route('admin.operations-whatsapp.conversations'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $response->assertJsonPath(
            'data.0.id',
            $operationsConversation->id
        );

        $this->assertNotEquals(
            $salesConversation->id,
            $response->json('data.0.id')
        );
    }

    public function test_operations_employee_cannot_read_sales_chat_by_id(): void
    {
        $operations = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Employee'
        );

        $sales = $this->createTestConversation(
            '9876543214',
            'sales'
        );

        $this->actingAs($operations)
            ->getJson(route(
                'admin.operations-whatsapp.messages',
                ['conversation' => $sales->id]
            ))
            ->assertForbidden();
    }

    public function test_operations_employee_cannot_send_to_sales_chat(): void
    {
        $operations = $this->createTestUser(
            UserType::OPERATIONS_EXECUTIVE,
            'Operations Employee'
        );

        $sales = $this->createTestConversation(
            '9876543215',
            'sales'
        );

        $this->actingAs($operations)
            ->postJson(route(
                'admin.operations-whatsapp.send',
                ['conversation' => $sales->id]
            ), [
                'message_type' => 'text',
                'message' => 'Unauthorized test',
            ])
            ->assertForbidden();
    }


public function test_operations_manager_can_view_shared_inbox(): void
{
    $manager = $this->createTestUser(
        UserType::OPERATIONS_MANAGER,
        'Operations Manager'
    );

    $conversation = $this->createTestConversation(
        '9876543231'
    );

    $this->actingAs($manager)
        ->getJson(route('admin.operations-whatsapp.conversations'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $conversation->id);
}

public function test_super_admin_can_view_operations_inbox(): void
{
    $superAdmin = $this->createTestUser(
        UserType::SUPER_ADMIN,
        'Super Admin'
    );

    $conversation = $this->createTestConversation(
        '9876543232'
    );

    $this->actingAs($superAdmin)
        ->getJson(route('admin.operations-whatsapp.conversations'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $conversation->id);
}

public function test_owner_can_view_operations_inbox(): void
{
    $owner = $this->createTestUser(
        UserType::OWNER,
        'Owner'
    );

    $conversation = $this->createTestConversation(
        '9876543233'
    );

    $this->actingAs($owner)
        ->getJson(route('admin.operations-whatsapp.conversations'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $conversation->id);
}


public function test_reading_operations_chat_does_not_clear_sales_unread_count(): void
{
    $employee = $this->createTestUser(
        \App\Models\UserType::OPERATIONS_EXECUTIVE,
        'Operations Read Test'
    );

    // Same customer, two independent channels.
    $operationsConversation = $this->createTestConversation(
        '9876543290',
        'operations'
    );

    $salesConversation = $this->createTestConversation(
        '9876543290',
        'sales'
    );

    $operationsConversation->update([
        'unread_count' => 2,
    ]);

    $salesConversation->update([
        'unread_count' => 3,
    ]);

    $this->actingAs($employee)
        ->postJson(
            route('admin.operations-whatsapp.read', [
                'conversation' => $operationsConversation->id,
            ])
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('read_cleared', true);

    // Operations unread counter is cleared.
    $this->assertEquals(
        0,
        $operationsConversation->fresh()->unread_count
    );

    // Sales unread counter remains unchanged.
    $this->assertEquals(
        3,
        $salesConversation->fresh()->unread_count
    );
}


public function test_operations_window_expires_after_24_hours(): void
{
    $conversation = $this->createTestConversation(
        '9876543211',
        'operations'
    );

    \App\Models\WhatsAppMessage::create([
        'conversation_id' => $conversation->id,
        'direction' => 'incoming',
        'sender_type' => 'customer',
        'message_type' => 'text',
        'body' => 'Customer enquiry',
        'message_at' => now()->subHours(25),
    ]);

    $window = app(
        \App\Services\WhatsApp\CustomerServiceWindow::class
    )->status($conversation);

    $this->assertFalse($window['open']);
    $this->assertSame('expired', $window['reason']);
}

public function test_new_customer_message_reopens_operations_window(): void
{
    $conversation = $this->createTestConversation(
        '9876543212',
        'operations'
    );

    foreach ([now()->subHours(30), now()->subMinutes(5)] as $at) {
        \App\Models\WhatsAppMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'incoming',
            'sender_type' => 'customer',
            'message_type' => 'text',
            'body' => 'Customer message',
            'message_at' => $at,
        ]);
    }

    $window = app(
        \App\Services\WhatsApp\CustomerServiceWindow::class
    )->status($conversation);

    $this->assertTrue($window['open']);
}

public function test_sales_message_does_not_reopen_operations_window(): void
{
    $operations = $this->createTestConversation(
        '9876543213',
        'operations'
    );

    $sales = $this->createTestConversation(
        '9876543213',
        'sales'
    );

    \App\Models\WhatsAppMessage::create([
        'conversation_id' => $operations->id,
        'direction' => 'incoming',
        'sender_type' => 'customer',
        'message_type' => 'text',
        'body' => 'Old Operations message',
        'message_at' => now()->subHours(30),
    ]);

    \App\Models\WhatsAppMessage::create([
        'conversation_id' => $sales->id,
        'direction' => 'incoming',
        'sender_type' => 'customer',
        'message_type' => 'text',
        'body' => 'New Sales message',
        'message_at' => now()->subMinutes(2),
    ]);

    $service = app(
        \App\Services\WhatsApp\CustomerServiceWindow::class
    );

    $this->assertFalse($service->status($operations)['open']);
    $this->assertTrue($service->status($sales)['open']);
}


}
