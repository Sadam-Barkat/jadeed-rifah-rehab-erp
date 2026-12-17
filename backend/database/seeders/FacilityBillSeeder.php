<?php

namespace Database\Seeders;

use App\Models\FacilityBill;
use App\Models\User;
use Illuminate\Database\Seeder;

class FacilityBillSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::query()->where('email', 'finance@jadeed.local')->first()
            ?? User::query()->where('email', 'admin@jadeed.local')->first()
            ?? User::query()->orderBy('id')->first();
        if (! $user) {
            return;
        }

        $rows = [
            ['electricity', 18500, 'LESCO'],
            ['water', 2500, 'WASA'],
            ['wasa', 3200, 'WASA bill'],
            ['internet', 4500, 'Fiber'],
            ['rent', 75000, 'Landlord'],
            ['sim_package', 1500, 'Jazz'],
            ['dhobhi', 8000, 'Laundry'],
            ['barber', 4500, 'Barber'],
            ['electricity', 17200, 'LESCO'],
            ['other', 6500, 'Misc facility'],
        ];

        $year = now()->format('Y');
        foreach ($rows as $i => [$type, $amount, $ref]) {
            $code = 'FB-'.$year.'-T'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
            FacilityBill::query()->updateOrCreate(
                ['bill_code' => $code],
                [
                    'bill_date' => now()->subDays(max(1, 18 - $i))->toDateString(),
                    'bill_type' => $type,
                    'amount' => $amount,
                    'payment_method' => 'bank',
                    'reference' => $ref,
                    'notes' => null,
                    'status' => 'posted',
                    'created_by' => $user->id,
                ]
            );
        }
    }
}
