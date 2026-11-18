<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class TestnetWalletController extends Controller
{
    public function index(): View
    {
        return view('testnet-wallet');
    }
}
