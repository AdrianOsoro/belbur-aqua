@extends('errors.layout')

@section('title', 'Something went wrong')
@section('text', 'It is not your fault. Try again in a minute. If you were saving something, check whether it was saved first.')
@section('action')
    <a href="">Try again</a>
@endsection
