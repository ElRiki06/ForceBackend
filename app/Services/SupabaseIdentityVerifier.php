<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CustomerAccessException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SupabaseIdentityVerifier
{
    public function verify(string $token): string
    {
        return $this->verifiedUser($token)['id'];
    }

    public function verifiedCustomer(string $token): VerifiedCustomerIdentity
    {
        $user = $this->verifiedUser($token);
        if (($user['is_anonymous'] ?? null) !== false || !empty($user['deleted_at'])
            || (!empty($user['banned_until']) && $this->timestamp($user['banned_until']) > time())) {
            throw new HttpException(401, 'Invalid session.');
        }
        $email = $user['email'] ?? null;
        $confirmed = $this->timestamp($user['email_confirmed_at'] ?? null);
        if (!is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || $confirmed <= 0 || $confirmed > time()) {
            throw new CustomerAccessException(403, 'email_not_verified', 'Confirmed email required.');
        }
        return new VerifiedCustomerIdentity($user['id'], $email);
    }

    private function timestamp(mixed $value): float
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) {
            return 0;
        }
        try {
            // format('U') also handles dates beyond 2038 on the prepared 32-bit PHP runtime.
            return (float) (new \DateTimeImmutable($value))->format('U');
        } catch (\Exception) {
            return 0;
        }
    }

    private function verifiedUser(string $token): array
    {
        $url = rtrim((string) config('force.supabase_url'), '/');
        $key = (string) config('force.publishable_key');
        if (!str_starts_with($url, 'https://') || $key === '') {
            throw new HttpException(503, 'Identity provider is not configured.');
        }
        try {
            // Supabase Auth verifies the actual token. Never trust a decoded payload alone.
            $response = Http::baseUrl($url)->acceptJson()->withHeaders(['apikey' => $key])
                ->withToken($token)->connectTimeout(3)->timeout(6)->withoutRedirecting()->get('/auth/v1/user');
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new HttpException(503, 'Identity provider unavailable.');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new HttpException(401, 'Invalid session.');
        }
        if (!$response->successful()) {
            throw new HttpException(503, 'Identity provider unavailable.');
        }
        $parts = explode('.', $token);
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = $payload === false ? null : json_decode($payload, true);
        $id = $response->json('id');
        if (!is_array($claims) || !is_string($id) || !Str::isUuid($id)
            || ($claims['sub'] ?? null) !== $id || ($claims['iss'] ?? null) !== $url.'/auth/v1'
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
            || ($claims['aud'] ?? null) !== 'authenticated'
            || (isset($claims['nbf']) && (!is_int($claims['nbf']) || $claims['nbf'] > time()))
            || $response->json('is_anonymous') === true) {
            throw new HttpException(401, 'Invalid session.');
        }
        return $response->json();
    }
}
