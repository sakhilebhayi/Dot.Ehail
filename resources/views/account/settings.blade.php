{{-- Account and sign-in for people who sign in through InfoDot (EA-4): identity, devices, data, closing the account. --}}
@if ($driver)
<x-driver-layout title="Account and sign-in">
    <x-slot:head>@vite(['resources/css/driver.css'])</x-slot:head>
    <x-slot:header><div class="dr-head"><h1>Account and sign-in</h1><p>{{ $user->name }}, {{ $user->email }}</p></div></x-slot:header>
    <div class="dr-page">@include('account._settings-body')</div>
</x-driver-layout>
@else
<x-passenger-layout title="Account and sign-in">
    <x-slot:head>@vite(['resources/css/passenger.css'])</x-slot:head>
    <x-slot:header><div class="eh-pagehead__text"><h1 class="eh-h1">Account and sign-in</h1><p class="eh-muted">{{ $user->name }}, {{ $user->email }}</p></div></x-slot:header>
    <div class="pax-page">@include('account._settings-body')</div>
</x-passenger-layout>
@endif
