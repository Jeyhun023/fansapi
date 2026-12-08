@extends('layout')

@section('title', $profile->username)

@section('content')
    <p><a href="{{ route('profiles.index') }}">All profiles</a></p>
    <h1>{{ $profile->name ?? $profile->username }}</h1>

    <table>
        <tr><th>Likes</th><td>{{ $profile->likes === null ? '-' : number_format($profile->likes) }}</td></tr>
        <tr><th>Last attempt</th><td>{{ $profile->last_attempt_at ?? 'Never' }}</td></tr>
        <tr><th>Last success</th><td>{{ $profile->last_success_at ?? 'Never' }}</td></tr>
        <tr><th>Last failure</th><td>{{ $profile->last_failure_at ?? 'None' }} {{ $profile->last_failure_reason }}</td></tr>
        <tr><th>Next refresh</th><td>{{ $profile->next_refresh_at ?? 'Due now' }}</td></tr>
    </table>

    <h2>Latest upstream calls</h2>
    <table>
        <thead><tr><th>Started</th><th>Call</th><th>Outcome</th><th>Reason</th><th>Job</th></tr></thead>
        <tbody>
            @forelse ($attempts as $attempt)
                <tr>
                    <td>{{ $attempt->started_at }}</td>
                    <td>{{ $attempt->number }}</td>
                    <td>{{ $attempt->outcome ?? 'No result' }}</td>
                    <td>{{ $attempt->reason }}</td>
                    <td>{{ $attempt->job_id }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No calls yet.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Full profile data</h2>
    <table>
        @foreach ($profile->data ?? [] as $field => $value)
            <tr><th>{{ $field }}</th><td>{{ is_string($value) ? strip_tags($value) : json_encode($value, JSON_UNESCAPED_SLASHES) }}</td></tr>
        @endforeach
    </table>
@endsection
