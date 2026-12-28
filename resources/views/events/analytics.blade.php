@extends($layout)

@section('title', 'Event Analytics')
@section('workspace-title', 'Event analytics')

@section('content')
    <div class="container-fluid py-4">
        <div class="mb-4">
            <h1 class="h3 mb-1">Event analytics</h1>
            <p class="text-muted mb-0">Track how visitors move from accessing an event to purchasing photos.</p>
        </div>

        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Event</th>
                            <th scope="col">Accessed</th>
                            <th scope="col">Used face search</th>
                            <th scope="col">Found matches</th>
                            <th scope="col">Added to cart</th>
                            <th scope="col">Purchased</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td>{{ $row['event']->title }}</td>
                                <td>{{ $row['accessed'] }}</td>
                                <td>
                                    {{ $row['used_face_search'] }}
                                    @if ($row['used_face_search_percent'] !== null)
                                        <small class="text-muted">({{ $row['used_face_search_percent'] }}% of accessed)</small>
                                    @endif
                                </td>
                                <td>
                                    {{ $row['found_matches'] }}
                                    @if ($row['found_matches_percent'] !== null)
                                        <small class="text-muted">({{ $row['found_matches_percent'] }}% of searches)</small>
                                    @endif
                                </td>
                                <td>
                                    {{ $row['added_to_cart'] }}
                                    @if ($row['added_to_cart_percent'] !== null)
                                        <small class="text-muted">({{ $row['added_to_cart_percent'] }}% of accessed)</small>
                                    @endif
                                </td>
                                <td>
                                    {{ $row['purchased'] }}
                                    @if ($row['purchased_percent_label'] !== null)
                                        <small class="text-muted">({{ $row['purchased_percent_label'] }})</small>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-5">No events to show.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-4">{{ $events->links() }}</div>
    </div>
@endsection
