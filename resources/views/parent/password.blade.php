@extends('parent.layouts.app')
@section('title', __('My password'))
@section('heading', __('My password'))

@section('content')
    @include('account._portal-form', ['action' => route('parent.password.update')])
    <div style="margin-top: 20px;">@include('partials.whatsapp-consent', ['person' => auth('guardians')->user(), 'action' => route('parent.whatsapp'), 'always' => true])</div>
@endsection
