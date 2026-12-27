@extends('layouts.admin')

@section('title', __('Add Income'))
@section('breadcrumb', __('Income & Expense > Income > Add'))

@section('content')
@include('admin.account.partials.transaction-form', ['kind' => 'income'])
@endsection
