<?php

namespace App\Http\Controllers;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function index(Request $request): View
    {
        $search = $request->string('q')->trim()->toString();

        return view('profiles.index', [
            'search' => $search,
            'profiles' => Profile::search($search)->orderBy('username')->simplePaginate(25)->withQueryString(),
        ]);
    }

    public function show(Profile $profile): View
    {
        return view('profiles.show', [
            'profile' => $profile,
            'attempts' => $profile->attempts()->latest('id')->limit(10)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'username' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
        ]);

        $profile = Profile::track($input['username']);
        RefreshProfile::dispatch($profile);

        return redirect()->route('profiles.index')->with('status', "Queued a refresh for {$profile->username}.");
    }
}
