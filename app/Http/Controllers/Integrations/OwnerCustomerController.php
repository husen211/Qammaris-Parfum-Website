<?php

namespace App\Http\Controllers\Integrations;

use App\Actions\Orders\AnonymizeCustomer;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\OnlineOrderCustomers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CustomerAddressUpdateRequest;
use App\Http\Requests\Admin\CustomerUpdateRequest;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Support\OwnerApi\CustomerData;
use App\Support\SearchMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** OWNER-API-01: the saved customers of online orders (ORD-05) for the Owner's assistant. */
class OwnerCustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $customers = Customer::query()->directory(SearchMatcher::term($data['search'] ?? null))->paginate(25);

        return response()->json([
            'customers' => $customers->map(fn (Customer $customer) => CustomerData::row($customer))->values(),
            'total' => $customers->total(), 'page' => $customers->currentPage(), 'pages' => $customers->lastPage(),
        ]);
    }

    /** The tier is asked of Qammaris App, so it is only here and never inside a change's transaction. */
    public function show(Customer $customer, MemberBenefits $benefits): JsonResponse
    {
        abort_if($customer->anonymized_at !== null, 404);

        return response()->json(['customer' => CustomerData::detail($customer) + ['member_tier' => $benefits->tierLabel($customer->phone)]]);
    }

    public function update(CustomerUpdateRequest $request, Customer $customer): JsonResponse
    {
        $customer->update($request->validated());

        return $this->changed($customer, 'Data pelanggan disimpan.');
    }

    public function updateAddress(CustomerAddressUpdateRequest $request, Customer $customer, CustomerAddress $address, OnlineOrderCustomers $customers): JsonResponse
    {
        $customers->updateAddress($address, $request->address(), $request->user());

        return $this->changed($customer, 'Alamat disimpan. Pesanan lama tetap memakai alamat yang tercatat saat itu.');
    }

    public function archiveAddress(Request $request, Customer $customer, CustomerAddress $address, OnlineOrderCustomers $customers): JsonResponse
    {
        abort_unless($address->customer_id === $customer->id, 404);
        $customers->archiveAddress($address, $request->user());

        return $this->changed($customer, 'Alamat diarsipkan. Pesanan lama tetap menyimpan salinannya.');
    }

    /** Cannot be undone, so it asks for the same word as the admin page. */
    public function anonymize(Request $request, Customer $customer, AnonymizeCustomer $anonymize): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'in:HAPUS']], ['confirm.*' => 'Tulis confirm HAPUS untuk menghapus data pelanggan ini.']);
        $anonymize->handle($customer, $request->user());

        return response()->json(['message' => 'Data pelanggan dihapus. Kode dan catatan uang pesanannya tetap ada.']);
    }

    private function changed(Customer $customer, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'customer' => CustomerData::detail($customer->fresh())]);
    }
}
