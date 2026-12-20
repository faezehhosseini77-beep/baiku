@extends('errors.shell')

@section('title', 'مهلت صفحه تمام شد')
@section('code', '419')
@section('heading', 'مهلت این صفحه تمام شده است')

@section('body')
    <p>صفحه مدت زیادی باز مانده بود یا از حساب خود خارج شده‌اید، برای همین فرم ارسال نشد.</p>
    <p>صفحه را دوباره باز کنید و کار را از نو انجام دهید.</p>
@endsection

@section('actions')
    <a class="btn btn-primary" href="/">بازگشت به فروشگاه</a>
    <a class="btn" href="/admin">پنل مدیریت</a>
@endsection
