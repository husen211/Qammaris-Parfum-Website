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
        return $this->answer($this->member->start($request->input('token'), $request->input('given_up')));
    }

    public function status(Request $request): JsonResponse
    {
        return $this->answer($this->member->status($request->input('token')));
    }

    /** The form as it is now, for a page that is loaded again. */
    public function keep(Request $request): JsonResponse
    {
        return $this->answer(['kept' => CheckoutMember::keep($request->input('token'), $request->input('draft'), $request->input('at'))]);
    }

    private function answer(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }
}
