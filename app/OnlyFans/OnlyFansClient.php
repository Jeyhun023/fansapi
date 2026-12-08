<?php

namespace App\OnlyFans;

use Illuminate\Support\Facades\Http;

final class OnlyFansClient
{
    public function __construct(private RequestSigner $signer) {}

    public function profile(string $username): ProfileData
    {
        $path = '/api2/v2/users/'.rawurlencode($username);
        $timeMs = (int) now()->getPreciseTimestamp(3);

        $response = Http::baseUrl(config('onlyfans.base_url'))
            ->withHeaders($this->signer->headers($path, $timeMs))
            ->withUserAgent(config('onlyfans.user_agent'))
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(config('onlyfans.connect_timeout'))
            ->timeout(config('onlyfans.timeout'))
            ->get($path)
            ->throw();

        return ProfileData::fromLiveResponse($response->json(), $username, $timeMs);
    }
}
