@extends('layouts.admin')

@section('title', __('Add Expense'))
@section('breadcrumb', __('Income & Expense > Expense > Add'))

@section('content')
@include('admin.account.partials.transaction-form', ['kind' => 'expense'])
@endsection
