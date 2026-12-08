<?php

namespace App\Services\Contact\Channels;

use App\Exceptions\ConnectionException;
use App\Models\Connection;
use App\Models\Contact;
use App\Services\Contact\ContactChannelInterface;
use App\Support\Errors\UpstreamError;
use App\Support\Errors\UpstreamProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class WhatsappApiwayChannel implements ContactChannelInterface
{
    private function base(): string
    {
        return \App\Services\Connection\Proxy\ApiwayConfig::baseUrl();
    }
    public function addContact(Connection $connection, array $data): Contact
    {
        // Validate input
        validator($data, [
            'name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string'],
        ])->validate();

        $phoneNumber = $data['phone_number'];
        $name = $data['name'];

        // Check if phone number exists on WhatsApp and get normalized data
        $phoneData = $this->verifyPhoneExists($connection, $phoneNumber);

        // Use normalized phone number from W-API
        $normalizedPhone = $phoneData['phoneNumber'];
        $lid = $phoneData['lid'] ?? null;

        // Check if contact already exists (unique by tenant_id, external_id,
        // channel) — or under its @lid alias, which is how a contact stored
        // with the other spelling of a Brazilian mobile is still recognised.
        $existingContact = Contact::where('tenant_id', $connection->tenant_id)
            ->where('channel', $connection->channel)
            ->where(fn ($query) => $query
                ->where('external_id', $normalizedPhone)
                ->when($lid, fn ($query) => $query->orWhere('lid', $lid)))
            ->first();

        // Already here, but through another connection: the same person, now
        // one of this connection's contacts too (ContactService links them).
        // Refusing would leave an attendant who cannot see that contact with
        // no way to write to a number from their own connection.
        if ($existingContact && ! $existingContact->connections()->whereKey($connection->id)->exists()) {
            return $existingContact;
        }

        if ($existingContact) {
            throw ValidationException::withMessages([
                'phone_number' => 'This contact already exists in your account.',
            ]);
        }

        // Create the contact with normalized phone number
        $contact = Contact::create([
            'tenant_id' => $connection->tenant_id,
            'external_id' => $normalizedPhone,
            'username' => $normalizedPhone,
            'name' => $name,
            'channel' => $connection->channel,
            'lid' => $lid,
        ]);

        Log::info('WhatsApp W-API: Contact created successfully', [
            'contact_id' => $contact->id,
            'phone_number' => $normalizedPhone,
            'lid' => $lid,
            'connection_id' => $connection->id,
        ]);

        return $contact;
    }

    /**
     * Verify if phone number exists on WhatsApp
     *
     * @return array Normalized phone data from W-API
     */
    private function verifyPhoneExists(Connection $connection, string $phoneNumber): array
    {
        $instanceId = $connection->credentials['instance_id'] ?? null;
        $token = $connection->credentials['token'] ?? null;

        if (!$instanceId || !$token) {
            throw new ConnectionException('Invalid connection credentials', 400);
        }

        try {
            $response = Http::timeout(30)
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $token,
                ])
                ->get($this->base() . '/v1/contacts/phone-exists', [
                    'instanceId' => $instanceId,
                    'phoneNumber' => $phoneNumber,
                ]);

            if ($response->failed()) {
                Log::error('WhatsApp W-API: Phone verification failed', [
                    'phone_number' => $phoneNumber,
                    'response' => $response->json(),
                    'status_code' => $response->status(),
                ]);

                throw new ConnectionException(
                    UpstreamError::message(
                        UpstreamProvider::ApiwayCore,
                        $response->json('message'),
                        upstreamCode: is_string($response->json('error')) ? $response->json('error') : null,
                        status: $response->status(),
                        context: ['connection_id' => $connection->id, 'operation' => 'phone-exists'],
                    ),
                    $response->status()
                );
            }

            // The core wraps every answer in `{success, data}`: reading
            // `exists` off the top level found nothing, and every number —
            // the connection's own included — was reported as not on
            // WhatsApp. The flat shape is still read, in case of an older core.
            $result = (array) $response->json();
            $payload = is_array($result['data'] ?? null) ? $result['data'] : $result;
            $exists = (bool) ($payload['exists'] ?? false);

            if (!$exists) {
                throw ValidationException::withMessages([
                    'phone_number' => 'This phone number is not registered on WhatsApp.',
                ]);
            }

            // The number comes back as a JID: `<phone>@s.whatsapp.net` names
            // the number WhatsApp actually uses (a Brazilian mobile may lose
            // its ninth digit there), `<id>@lid` only an alias — then the
            // number typed is kept and the alias stored beside it, the same
            // pairing the webhook handler keys contacts by.
            [$user, $server] = array_pad(explode('@', (string) ($payload['jid'] ?? ''), 2), 2, '');
            $user = preg_replace('/\D/', '', explode(':', $user)[0]);
            $typed = preg_replace('/\D/', '', $phoneNumber);

            $normalized = $server === 's.whatsapp.net' && $user !== ''
                ? $user
                : (string) ($payload['phoneNumber'] ?? ($typed !== '' ? $typed : $phoneNumber));
            $lid = $server === 'lid' && $user !== '' ? $user.'@lid' : ($payload['lid'] ?? null);

            Log::info('WhatsApp W-API: Phone verified successfully', [
                'normalized_phone' => $normalized,
                'lid' => $lid,
            ]);

            return [
                'phoneNumber' => $normalized,
                'lid' => $lid,
            ];

        } catch (ValidationException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('WhatsApp W-API: Phone verification exception', [
                'phone_number' => $phoneNumber,
                'error' => $e->getMessage(),
            ]);

            // The exception text here is transport noise (cURL, TLS, a Guzzle
            // wrapper) — nothing a person adding a contact can act on.
            throw new ConnectionException('Não foi possível verificar este número no WhatsApp agora. Tente novamente em instantes.', 500);
        }
    }
}
