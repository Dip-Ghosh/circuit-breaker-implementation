<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Demo accounts, one per role. All use the password "password".
 * For local development and automated tests only.
 */
class UserSeeder extends Seeder
{
    public const PASSWORD = 'password';

    /** @var array<int, array{name: string, email: string, phone: string, role: string}> */
    public const ACCOUNTS = [
        ['name' => 'Ayesha Rahman', 'email' => 'admin@example.com', 'phone' => '01700000001', 'role' => 'Super Admin'],
        ['name' => 'Tanvir Hasan', 'email' => 'catalog@example.com', 'phone' => '01700000002', 'role' => 'Catalog Manager'],
        ['name' => 'Nusrat Jahan', 'email' => 'orders@example.com', 'phone' => '01700000003', 'role' => 'Order/Warehouse Manager'],
        ['name' => 'Farhan Ahmed', 'email' => 'analyst@example.com', 'phone' => '01700000004', 'role' => 'Finance/Analytics Viewer'],
        ['name' => 'Sadia Islam', 'email' => 'support@example.com', 'phone' => '01700000005', 'role' => 'Support Agent'],
        ['name' => 'Rafiq Chowdhury', 'email' => 'customer@example.com', 'phone' => '01700000010', 'role' => 'Customer'],
        ['name' => 'Mitu Akter', 'email' => 'mitu@example.com', 'phone' => '01700000011', 'role' => 'Customer'],
        ['name' => 'Imran Hossain', 'email' => 'imran@example.com', 'phone' => '01700000012', 'role' => 'Customer'],
    ];

    public function run(): void
    {
        $password = Hash::make(self::PASSWORD);

        foreach (self::ACCOUNTS as $account) {
            $user = User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'],
                    'phone' => $account['phone'],
                    'password' => $password,
                    'is_banned' => false,
                ],
            );

            // Not mass-assignable on purpose; set directly for demo accounts.
            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $user->syncRoles([$account['role']]);
        }
    }
}
