@extends('parent.layouts.app')
@section('title', __('My password'))
@section('heading', __('My password'))

@section('content')
    @include('account._portal-form', ['action' => route('parent.password.update')])
@endsection
