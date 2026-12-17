@extends('errors::minimal')

@section('title', __('Down for maintenance'))
@section('code', '503')
@section('message', __('Briefly unavailable for scheduled maintenance. Check back in a minute.'))
