<?php

namespace Database\Seeders;

use App\Models\CanteenCategory;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

/**
 * Module 10 (Canteen §1) — Default Categories (doc-specified ৯টি):
 * সকালের নাশতা, দুপুরের খাবার, বিকালের নাশতা, রাতের খাবার (Residential),
 * পানীয়, ফাস্ট ফুড, মিষ্টি ও ডেজার্ট, ফল ও সালাদ, স্টেশনারি।
 *
 * Available Time doc example: সকাল ৭-১০, দুপুর ১২-২।
 * Meal times (§6): snacks বিকাল ৪-৫টা, dinner রাত ৭-৮টা।
 */
class CanteenCategorySeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            ['name_bn' => 'সকালের নাশতা', 'name_en' => 'Breakfast', 'available_from' => '07:00', 'available_to' => '10:00'],
            ['name_bn' => 'দুপুরের খাবার', 'name_en' => 'Lunch', 'available_from' => '12:00', 'available_to' => '14:00'],
            ['name_bn' => 'বিকালের নাশতা', 'name_en' => 'Snacks', 'available_from' => '16:00', 'available_to' => '17:00'],
            ['name_bn' => 'রাতের খাবার', 'name_en' => 'Dinner', 'available_from' => '19:00', 'available_to' => '20:00'],
            ['name_bn' => 'পানীয়', 'name_en' => 'Beverages', 'available_from' => null, 'available_to' => null],
            ['name_bn' => 'ফাস্ট ফুড', 'name_en' => 'Fast Food', 'available_from' => null, 'available_to' => null],
            ['name_bn' => 'মিষ্টি ও ডেজার্ট', 'name_en' => 'Sweets & Dessert', 'available_from' => null, 'available_to' => null],
            ['name_bn' => 'ফল ও সালাদ', 'name_en' => 'Fruits & Salad', 'available_from' => null, 'available_to' => null],
            ['name_bn' => 'স্টেশনারি', 'name_en' => 'Stationery', 'available_from' => null, 'available_to' => null],
        ];

        foreach (Tenant::all() as $tenant) {
            foreach ($defaults as $index => $default) {
                CanteenCategory::firstOrCreate(
                    [
                        'tenant_id' => $tenant->id,
                        'name_en' => $default['name_en'],
                    ],
                    [
                        'name_bn' => $default['name_bn'],
                        'display_order' => $index + 1,
                        'available_from' => $default['available_from'],
                        'available_to' => $default['available_to'],
                        'status' => CanteenCategory::STATUS_ACTIVE,
                    ]
                );
            }
        }
    }
}
