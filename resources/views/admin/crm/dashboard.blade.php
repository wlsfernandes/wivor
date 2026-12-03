@extends('layouts.master')
@section('title', 'CRM')
@section('content')
    <div class="container-fluid py-4">
        <h1 class="h3 mb-3">CRM</h1>

        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif

        @if ($delivery['state']->is_paused)
            <div class="alert alert-danger d-flex flex-wrap justify-content-between align-items-center gap-2" role="alert">
                <div>
                    <strong>CRM sending is paused.</strong>
                    {{ $delivery['state']->pause_reason }}
                    @if ($delivery['state']->paused_at)
                        <span class="text-nowrap">(since {{ $delivery['state']->paused_at->timezone(\App\Models\CrmCampaign::SCHEDULE_TIMEZONE)->format('M j, Y g:i A T') }})</span>
                    @endif
                </div>
                <form method="POST" action="{{ route('admin.crm.delivery.resume') }}" onsubmit="return confirm('Resume CRM sending? Fix the cause first.')">
                    @csrf
                    <button class="btn btn-light">Resume sending</button>
                </form>
            </div>
        @endif

        <p class="text-muted">{{ number_format($delivery['sentInLastDay']) }} of {{ number_format($delivery['dailyLimit']) }} sent in the last 24 hours · {{ $delivery['rateLabel'] }} per second</p>

        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-body">
                        <p class="text-muted mb-1">Unique contacts</p>
                        <h2 class="h4 mb-0">{{ number_format($summary['contacts']) }}</h2>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card">
                    <div class="card-body">
                        <p class="text-muted mb-1">Events with participants</p>
                        <h2 class="h4 mb-0">{{ number_format($summary['linkedEvents']) }}</h2>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card">
                    <div class="card-body">
                        <p class="text-muted mb-1">CSV imports</p>
                        <h2 class="h4 mb-0">{{ number_format($summary['imports']) }}</h2>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
