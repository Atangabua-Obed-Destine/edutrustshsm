@extends('layouts.admin')

@section('title', __('Income List'))
@section('breadcrumb', __('Income & Expense > Income'))

@section('content')
@include('admin.account.partials.transactions-index', ['kind' => 'income', 'rows' => $incomes])
@endsection
