<?php

namespace Database\Seeders;

use App\Models\TICKETING\TicketCategory;
use App\Models\TICKETING\TicketPriority;
use App\Models\TICKETING\TicketQueue;
use Illuminate\Database\Seeder;

class TicketingSeeder extends Seeder
{
    public function run(): void
    {
        $general = TicketQueue::firstOrCreate(
            ['tktq_code' => 'GENERAL'],
            [
                'tktq_name' => 'General',
                'tktq_desc' => 'Default internal support queue.',
                'tktq_is_active' => true,
                'created_by' => 'SYSTEM',
                'updated_by' => 'SYSTEM',
            ]
        );

        $priorities = [
            ['code' => 'critical', 'name' => 'Critical', 'order' => 1, 'response' => 2, 'resolution' => 8, 'color' => 'red', 'default' => false],
            ['code' => 'high', 'name' => 'High', 'order' => 2, 'response' => 4, 'resolution' => 24, 'color' => 'orange', 'default' => false],
            ['code' => 'medium', 'name' => 'Medium', 'order' => 3, 'response' => 8, 'resolution' => 40, 'color' => 'blue', 'default' => true],
            ['code' => 'low', 'name' => 'Low', 'order' => 4, 'response' => 24, 'resolution' => 80, 'color' => 'grey', 'default' => false],
        ];

        foreach ($priorities as $priority) {
            TicketPriority::firstOrCreate(
                ['tktp_code' => $priority['code']],
                [
                    'tktp_name' => $priority['name'],
                    'tktp_order' => $priority['order'],
                    'tktp_is_active' => true,
                    'tktp_is_default' => $priority['default'],
                    'tktp_response_hours' => $priority['response'],
                    'tktp_resolution_hours' => $priority['resolution'],
                    'tktp_color' => $priority['color'],
                    'created_by' => 'SYSTEM',
                    'updated_by' => 'SYSTEM',
                ]
            );
        }

        $categories = [
            ['code' => 'incident', 'name' => 'Incident'],
            ['code' => 'request', 'name' => 'Request'],
            ['code' => 'bug', 'name' => 'Bug'],
            ['code' => 'access', 'name' => 'Access'],
            ['code' => 'hardware', 'name' => 'Hardware'],
            ['code' => 'other', 'name' => 'Other'],
        ];

        foreach ($categories as $category) {
            TicketCategory::firstOrCreate(
                ['tktc_code' => $category['code']],
                [
                    'tktc_name' => $category['name'],
                    'tktc_is_active' => true,
                    'tktq_id' => $general->id,
                    'created_by' => 'SYSTEM',
                    'updated_by' => 'SYSTEM',
                ]
            );
        }
    }
}
