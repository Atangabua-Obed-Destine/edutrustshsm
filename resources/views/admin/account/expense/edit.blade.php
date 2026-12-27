@extends('layouts.admin')

@section('title', __('Edit Expense'))
@section('breadcrumb', __('Income & Expense > Expense > Edit'))

@section('content')
@include('admin.account.partials.transaction-form', ['kind' => 'expense', 'row' => $expense])
@endsection
