@extends('layouts.app')

@section('content')
    <section class="dashboard-page workspace-page" aria-labelledby="approval-page-title">
        <header class="dashboard-page-header dashboard-page-header-with-actions flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 bg-transparent bg-none pb-6 shadow-none">
            <x-workspace-heading icon="shield">
                <h1 id="approval-page-title">Barangay secretary approvals</h1>
            </x-workspace-heading>
        </header>

        @if (session('status'))<div class="success rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900" role="status">{{ session('status') }}</div>@endif

        @if ($secretaryAccessRequests->isNotEmpty())
            <section id="existing-accounts" class="workflow-card focus-workspace-card rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
                <div class="workflow-head">
                    <div><h2 class="section-title">Existing-account requests</h2><p>Verify the requester’s identity before approving. Approval gives the requested login access to the original account and its records.</p></div>
                    <x-status-badge status="pending">{{ $secretaryAccessRequests->count() }} pending</x-status-badge>
                </div>
                <div class="municipal-approval-list">
                    @foreach ($secretaryAccessRequests as $access)
                        <article class="municipal-approval-item rounded-xl border border-slate-200 p-5">
                            <div class="approval-details">
                                <div><span>Original account</span><strong>{{ $access->user->name }}</strong><span>{{ $access->user->email }} · {{ $access->user->staff_id }}</span></div>
                                <div><span>Requested login</span><strong>{{ $access->name }}</strong><span>{{ $access->email }} · {{ $access->staff_id }}</span></div>
                                <div><span>Barangay</span><strong>{{ $access->barangay->name }}</strong></div>
                            </div>
                            <div class="approval-actions flex flex-wrap items-center gap-2">
                                <form method="POST" action="{{ route('municipal.secretary-access.approve', $access) }}">@csrf<button type="submit">Approve access</button></form>
                                <form method="POST" action="{{ route('municipal.secretary-access.reject', $access) }}">@csrf<button type="submit" class="danger-button">Reject request</button></form>
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="workflow-card focus-workspace-card rounded-xl border border-slate-200 bg-white bg-none shadow-sm min-w-0 p-5 sm:p-6">
            <div class="workflow-head flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-4">
                <div><h2 class="section-title text-lg font-semibold text-slate-900">Secretary registrations</h2><p>Confirm the staff identity and assigned barangay before approval.</p></div>
                <x-status-badge :status="$secretaryApprovalRequests->isEmpty() ? 'neutral' : 'pending'">{{ $secretaryApprovalRequests->count() }} pending</x-status-badge>
            </div>
            @if ($secretaryApprovalRequests->isEmpty())
                <div class="dashboard-empty-state rounded-xl border border-dashed border-slate-300 bg-slate-50 p-8 text-center text-slate-600"><span class="empty-icon"><x-app-icon name="check" /></span><strong>No first-time registrations pending</strong></div>
            @else
                <div class="municipal-approval-list">
                    @foreach ($secretaryApprovalRequests as $secretary)
                        <article class="municipal-approval-item rounded-xl border border-slate-200 bg-white bg-none shadow-sm p-5">
                            <div class="approval-identity"><span class="account-avatar">{{ str($secretary->name)->substr(0, 1)->upper() }}</span><div><strong>{{ $secretary->name }}</strong><span>{{ $secretary->email }}</span></div></div>
                            <div class="approval-details"><div><span>User ID</span><strong>{{ $secretary->staff_id ?: 'Not provided' }}</strong></div><div><span>Barangay</span><strong>{{ $secretary->barangay?->name ?? 'Not assigned' }}</strong></div><div><span>Registered</span><strong>{{ $secretary->created_at->format('M d, Y') }}</strong></div></div>
                            <div class="approval-actions flex flex-wrap items-center gap-2">
                                <form method="POST" action="{{ route('municipal.secretaries.approve', $secretary) }}">@csrf<button type="submit">Approve</button></form>
                                <form method="POST" action="{{ route('municipal.secretaries.reject', $secretary) }}" onsubmit="return confirm('Reject this secretary registration?')">@csrf<button type="submit" class="danger-button">Reject</button></form>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    </section>
@endsection
