@extends('errors::minimal')

@section('title', __('Bad Request'))
@section('code', '400')
@section('message', request()->routeIs('auth.discourse') && $exception->getMessage() !== '' ? $exception->getMessage() : __('Bad Request'))
