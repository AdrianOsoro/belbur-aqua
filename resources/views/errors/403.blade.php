@extends('errors.layout')

@section('title', 'You cannot open this page')
@section('text', 'Your account does not have access to it. Ask an administrator if you need it.')
@section('action')
    <a href="/">Go to the start page</a>
@endsection
