@extends('layouts.apply')
@section('title', __('My password'))

@section('content')
    <h1 style="font-size:1.35rem; font-weight:700; color:#0f172a; margin-bottom:16px;">{{ __('My password') }}</h1>
    @include('account._portal-form', ['action' => route('apply.password.update')])
    <div style="margin-top: 20px;">@include('partials.whatsapp-consent', ['person' => auth('applicant')->user(), 'action' => route('apply.whatsapp'), 'always' => true])</div>
@endsection
