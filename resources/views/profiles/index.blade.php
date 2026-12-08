@extends('layout')

@section('content')
    <h1>Profiles</h1>

    @if (session('status'))
        <p class="status" role="status">{{ session('status') }}</p>
    @endif

    <form method="post" action="{{ route('profiles.store') }}">
        @csrf
        <label for="username">Username</label>
        <input id="username" name="username" value="{{ old('username') }}" placeholder="madison420ivy" required>
        <button>Fetch</button>
        @error('username') <p class="error">{{ $message }}</p> @enderror
    </form>

    <form method="get" action="{{ route('profiles.index') }}">
        <label for="q">Search</label>
        <input id="q" name="q" value="{{ $search }}">
        <button>Search</button>
    </form>

    <table>
        <thead>
            <tr><th>Username</th><th>Name</th><th>Likes</th><th>Last attempt</th><th>Last success</th><th>Last failure</th></tr>
        </thead>
        <tbody>
            @forelse ($profiles as $profile)
                <tr>
                    <td><a href="{{ route('profiles.show', $profile) }}">{{ $profile->username }}</a></td>
                    <td>{{ $profile->name ?? '-' }}</td>
                    <td>{{ $profile->likes === null ? '-' : number_format($profile->likes) }}</td>
                    <td>{{ $profile->last_attempt_at?->diffForHumans() ?? 'Never' }}</td>
                    <td>{{ $profile->last_success_at?->diffForHumans() ?? 'Never' }}</td>
                    <td>{{ $profile->last_failure_at?->diffForHumans() ?? 'None' }} {{ $profile->last_failure_reason }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No profiles found.</td></tr>
            @endforelse
        </tbody>
    </table>

    {{ $profiles->links('pagination::simple-bootstrap-5') }}
@endsection
