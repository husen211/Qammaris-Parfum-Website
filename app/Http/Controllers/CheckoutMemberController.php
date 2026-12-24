<?php

namespace App\Http\Controllers;

use App\Actions\Orders\CheckoutMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** MEMBER-03: what the "Poin & voucher member" card of the checkout asks. No session or cookie: the token names the checkout. */
class CheckoutMemberController extends Controller
{
    public function __construct(private readonly CheckoutMember $member) {}

    public function start(Request $request): JsonResponse
    {
        return $this->answer($this->member->start($request->input('token'), $request->boolean('fresh'), $request->input('draft')));
    }

    public function status(Request $request): JsonResponse
    {
        return $this->answer($this->member->status($request->input('token')));
    }

    private function answer(array $state): JsonResponse
    {
        return response()->json($state)->header('Cache-Control', 'no-store, private');
    }
}
