<?php

namespace App\Services\OnlyFans;

use App\Data\ProfileData;
use App\Exceptions\ProfileFetchException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class OnlyFansClient
{
    public function __construct(private RequestSigner $signer) {}

    /**
     * @throws ProfileFetchException
     */
    public function profile(string $username): ProfileData
    {
        $timeMs = $this->currentTimeMs();

        try {
            $response = $this->get($username, $timeMs)->throw();
        } catch (RequestException|ConnectionException $exception) {
            throw ProfileFetchException::fromHttpError($exception);
        }

        return ProfileData::fromResponse($response->json(), $username, $timeMs);
    }

    /**
     * The raw response, whatever its status.
     */
    public function get(string $username, ?int $timeMs = null): Response
    {
        $path = '/api2/v2/users/'.rawurlencode($username);

        return Http::baseUrl(config('onlyfans.base_url'))
            ->withHeaders($this->signer->headers($path, $timeMs ?? $this->currentTimeMs()))
            ->withUserAgent(config('onlyfans.user_agent'))
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(config('onlyfans.connect_timeout'))
            ->timeout(config('onlyfans.timeout'))
            ->get($path);
    }

    private function currentTimeMs(): int
    {
        return (int) now()->getPreciseTimestamp(3);
    }
}
