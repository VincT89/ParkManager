<?php

namespace App\Http\Controllers;

use App\Models\Management;
use App\Models\Payment;
use App\Services\ActivityRecorder;
use App\Services\PaymentConfiguration;
use App\Tenancy\ParkingContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentSettingsController extends Controller
{
    public function edit(ParkingContext $context, PaymentConfiguration $configuration)
    {
        $settings = $configuration->forManagement();
        $stripe = $settings['stripe'] ?? [];

        return view('management.payments', [
            'management' => $context->management,
            'enabled' => (bool) (($settings['enabled'] ?? false) && ($stripe['enabled'] ?? false)),
            'mode' => str_starts_with($stripe['public_key'] ?? '', 'pk_live_') ? 'live' : 'test',
            'publicKey' => $stripe['public_key'] ?? '',
            'hasSecret' => filled($stripe['secret_key'] ?? null),
            'hasWebhookSecret' => filled($stripe['webhook_secret'] ?? null),
            'webhookUrl' => route('management.webhooks.stripe', $context->management->public_key),
            'reviewPayments' => Payment::with('reservation')->where('provider', 'stripe')
                ->where('raw_data->requires_review', true)->latest()->paginate(15),
        ]);
    }

    public function update(Request $request, ParkingContext $context, PaymentConfiguration $configuration)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'mode' => ['required', 'in:test,live'],
            'public_key' => ['nullable', 'string', 'max:255', 'regex:/\Apk_(test|live)_[a-zA-Z0-9]+\z/'],
            'credentials' => ['sometimes', 'array:secret_key,webhook_secret'],
            'credentials.secret_key' => ['nullable', 'string', 'max:255', 'regex:/\A(sk|rk)_(test|live)_[a-zA-Z0-9]+\z/'],
            'credentials.webhook_secret' => ['nullable', 'string', 'max:255', 'regex:/\Awhsec_[a-zA-Z0-9]+\z/'],
        ], [
            'public_key.regex' => 'Inserisci una chiave pubblica Stripe valida (pk_test_ oppure pk_live_).',
            'credentials.secret_key.regex' => 'Inserisci una chiave segreta Stripe valida per la modalità scelta.',
            'credentials.webhook_secret.regex' => 'Inserisci il segreto di firma Stripe che inizia con whsec_.',
        ]);

        DB::transaction(function () use ($data, $context, $configuration): void {
            $management = Management::lockForUpdate()->findOrFail($context->management->id);
            $settings = $configuration->forManagement($management);
            $previous = $settings['stripe'] ?? [];
            $stripe = array_replace($previous, ['enabled' => (bool) $data['enabled'], 'public_key' => $data['public_key'] ?? null]);
            foreach (['secret_key', 'webhook_secret'] as $name) {
                if (filled($data['credentials'][$name] ?? null)) {
                    $stripe[$name] = $data['credentials'][$name];
                }
            }
            foreach (['public_key', 'secret_key'] as $name) {
                if (filled($stripe[$name] ?? null) && ! str_contains($stripe[$name], '_'.$data['mode'].'_')) {
                    throw ValidationException::withMessages([$name === 'public_key' ? $name : 'credentials.'.$name => 'Le chiavi devono appartenere entrambe alla modalità scelta.']);
                }
            }
            if (($stripe['public_key'] ?? null) !== ($previous['public_key'] ?? null)
                && (filled($previous['public_key'] ?? null) || filled($previous['secret_key'] ?? null))) {
                foreach (['secret_key', 'webhook_secret'] as $name) {
                    if (blank($data['credentials'][$name] ?? null)) {
                        throw ValidationException::withMessages(['credentials.'.$name => 'Quando cambi account o modalità, inserisci anche questo dato del nuovo collegamento.']);
                    }
                }
            }
            if ($stripe['enabled']) {
                foreach (['public_key', 'secret_key', 'webhook_secret'] as $name) {
                    if (blank($stripe[$name] ?? null)) {
                        throw ValidationException::withMessages([$name === 'public_key' ? $name : 'credentials.'.$name => 'Completa il collegamento prima di abilitarlo.']);
                    }
                }
            }
            $changedCredentials = collect(['public_key', 'secret_key', 'webhook_secret'])
                ->contains(fn ($key) => ($stripe[$key] ?? null) !== ($previous[$key] ?? null));
            if ($changedCredentials && Payment::withoutGlobalScopes()->where('provider', 'stripe')->where('status', 'pending')
                ->whereHas('reservation.parking', fn ($query) => $query->where('management_id', $management->id))->exists()) {
                throw ValidationException::withMessages(['public_key' => 'Ci sono pagamenti Stripe in attesa. Attendi la loro conclusione prima di cambiare le chiavi.']);
            }
            $settings['stripe'] = $stripe;
            $settings['enabled'] = ($settings['enabled'] ?? false) || $stripe['enabled'];
            $settings['currency'] = 'EUR';
            $management->payment_settings = $settings;
            $management->uses_legacy_payments = false;
            $management->save();
            app(ActivityRecorder::class)->record('updated', $management, ['payment_settings' => true]);
        });

        return redirect()->route('management.payments.edit')->with('success', 'Configurazione Stripe salvata.');
    }
}
