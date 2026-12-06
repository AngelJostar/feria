<?php

namespace App\Services;

use App\Models\FeriaAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountAccess
{
    public function __construct(private CustomerWalletProvisioning $walletProvisioning) {}

    /** @param array{username?: mixed, password?: mixed, name?: mixed, policyAccepted?: mixed, policyVersion?: mixed} $input */
    public function authenticate(#[\SensitiveParameter] array $input, bool $registering): FeriaAccount
    {
        if (is_string($input['username'] ?? null)) {
            $input['username'] = strtolower(ltrim(trim($input['username']), '@'));
        }
        $data = Validator::make($input, [
            'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{2,23}$/D'],
            'password' => ['required', 'string', 'max:128', $registering ? 'min:'.AccountPasswordPolicy::registrationMinimum() : 'min:1'],
            'name' => $registering ? ['required', 'string', 'min:2', 'max:60'] : ['exclude'],
            'policyAccepted' => $registering ? ['accepted'] : ['exclude'],
            'policyVersion' => $registering ? ['required', Rule::in([config('feria.policy.version')])] : ['exclude'],
        ], [
            'username.regex' => 'Usa de 3 a 24 letras, números o guion bajo. Empieza con una letra.',
            'password.min' => 'Usa una contraseña de al menos '.AccountPasswordPolicy::registrationMinimum().' caracteres.',
            'policyAccepted.accepted' => 'Lee y acepta las condiciones de billetera y comisiones para continuar.',
            'policyVersion.in' => 'Las condiciones cambiaron. Actualiza la página y vuelve a leerlas.',
        ])->validate();

        if (! $registering) {
            if (! Auth::guard('web')->once(['username' => $data['username'], 'password' => $data['password']])) {
                throw ValidationException::withMessages(['username' => 'El usuario o la contraseña no son correctos para este acceso.']);
            }

            $account = Auth::guard('web')->user();
            $this->walletProvisioning->dispatchFor($account);

            return $account;
        }

        try {
            $account = DB::transaction(function () use ($data): FeriaAccount {
                $account = FeriaAccount::create([
                    'username' => $data['username'], 'name' => $data['name'], 'password' => $data['password'],
                ]);
                $document = config('feria.policy_document');
                DB::table('feria_customer_consents')->insert([
                    'id' => (string) Str::uuid(), 'account_id' => $account->id,
                    'policy_version' => config('feria.policy.version'),
                    'document_hash' => hash('sha256', $document), 'document' => $document,
                    'accepted_at' => now(),
                ]);

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => 'Ese usuario no está disponible. Elige otro o inicia sesión.']);
        }

        $this->walletProvisioning->dispatchFor($account);

        return $account;
    }
}
