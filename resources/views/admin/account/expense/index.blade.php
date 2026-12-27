@extends('layouts.admin')

@section('title', __('Expense List'))
@section('breadcrumb', __('Income & Expense > Expense'))

@section('content')
@include('admin.account.partials.transactions-index', ['kind' => 'expense', 'rows' => $expenses])
@endsection
