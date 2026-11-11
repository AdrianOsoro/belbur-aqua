@extends('documents.layout')

@section('title', 'Water bill')

@section('reference')
    @include('documents.partials.bill-reference')
@endsection

@section('content')
    @include('documents.partials.bill-content')
@endsection
