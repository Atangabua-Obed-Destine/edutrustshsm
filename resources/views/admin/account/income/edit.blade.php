@extends('layouts.admin')

@section('title', __('Edit Income'))
@section('breadcrumb', __('Income & Expense > Income > Edit'))

@section('content')
@include('admin.account.partials.transaction-form', ['kind' => 'income', 'row' => $income])
@endsection
