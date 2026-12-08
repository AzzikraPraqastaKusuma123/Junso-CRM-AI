@extends('errors.layout')
@section('code', '403')
@section('title', 'Halaman ini bukan untuk akun Anda')
@section('message', $exception->getMessage() ?: 'Akses halaman ini dibatasi sesuai peran akun. Kalau menurut Anda ini keliru, hubungi Administrator.')
