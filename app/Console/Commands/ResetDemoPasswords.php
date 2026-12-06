<?php

namespace App\Console\Commands;

use App\Models\FeriaAccount;
use App\Services\AccountPasswordPolicy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

#[Signature('feria:demo-passwords {--password= : Contraseña para las cuentas de la demo local}')]
#[Description('Actualiza las contraseñas de Feria y revoca sus sesiones; disponible solo en la demo local')]
class ResetDemoPasswords extends Command
{
    public function handle(): int
    {
        if (! AccountPasswordPolicy::isDemo()) {
            $this->error('Esta operación requiere el modo de contraseñas demo en un entorno local o de pruebas.');

            return self::FAILURE;
        }

        $validator = Validator::make(['password' => $this->option('password')], [
            'password' => ['required', 'string', 'min:4', 'max:128'],
        ]);
        if ($validator->fails()) {
            $this->error('Indica --password con una contraseña de 4 a 128 caracteres.');

            return self::FAILURE;
        }

        $password = $validator->validated()['password'];
        $count = DB::transaction(function () use ($password): int {
            $accounts = FeriaAccount::query()->orderBy('id')->lockForUpdate()->get();
            foreach ($accounts as $account) {
                $account->password = $password;
                $account->session_version++;
                $account->remember_token = Str::random(60);
                $account->save();
                DB::table('feria_sessions')->where('user_id', $account->id)->delete();
                $account->tokens()->delete();
            }

            return $accounts->count();
        });
        $this->info("Contraseña actualizada en {$count} cuentas de Feria. Las sesiones anteriores quedaron cerradas.");

        return self::SUCCESS;
    }
}
