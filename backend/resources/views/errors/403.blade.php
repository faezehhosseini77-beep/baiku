@extends('errors.shell')

@php
    // ForceHttps can refuse a request (403) before the session starts: only touch the
    // session-backed guard (and the CSRF token below) when there is a session.
    $user = request()->hasSession() ? auth()->guard('web')->user() : null;
    $isStaff = $user?->isStaff() ?? false;
@endphp

@section('title', 'دسترسی ممکن نیست')
@section('code', '403')
@section('heading', 'به این بخش دسترسی ندارید')

@section('body')
    @if ($isStaff)
        <p>نقش حساب شما اجازهٔ دیدن این بخش از پنل مدیریت را نمی‌دهد. اگر به آن نیاز دارید، به مدیر فروشگاه بگویید.</p>
    @elseif ($user)
        <p>این بخش مخصوص مدیران و کارکنان فروشگاه است و حساب مشتری به آن راه ندارد.</p>
        <p>اگر حساب مدیریت هم دارید، اول از حساب مشتری خارج شوید و سپس با آن وارد شوید.</p>
    @else
        <p>اجازهٔ دیدن این صفحه را ندارید.</p>
    @endif
@endsection

@section('actions')
    @if ($isStaff)
        <a class="btn btn-primary" href="/admin">بازگشت به پنل مدیریت</a>
        <a class="btn" href="/">رفتن به فروشگاه</a>
    @else
        <a class="btn btn-primary" href="/">بازگشت به فروشگاه</a>
        @if ($user)
            <form method="POST" action="{{ route('site.logout') }}">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <button type="submit" class="btn">خروج و ورود با حساب مدیریت</button>
            </form>
        @endif
    @endif
@endsection
