<?php

namespace App\License\Controllers\Admin;

use App\Model\Product\Product;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ClientController extends Controller
{
    public function viewClients(Request $request): JsonResponse
    {
        $search = $request->input('search-query', $request->input('search_query', ''));

        $query = User::select('id', 'first_name', 'last_name', 'email')
            ->when($search, function ($q) use ($search): void {
                $q->where(function ($q2) use ($search): void {
                    $q2->where('first_name', 'like', likePattern($search))
                        ->orWhere('last_name', 'like', likePattern($search))
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [likePattern($search)])
                        ->orWhere('email', 'like', likePattern($search));
                });
            })
            ->orderBy('first_name');

        $paginated = $query->paginate(15, ['*'], 'page', $request->input('page', 1));

        $paginated->getCollection()->transform(fn ($u): array => [
            'client_id' => $u->id,
            'full_name' => self::label($u),
            'email' => $u->email,
        ]);

        return successResponse('', $paginated);
    }

    /** Many clients share a name; the email tells them apart. */
    public static function label(User $user): string
    {
        return trim($user->first_name.' '.$user->last_name).' ('.$user->email.')';
    }

    public function viewProducts(): JsonResponse
    {
        $products = Product::select('id', 'name')
            ->orderBy('name')
            ->get()
            ->map(fn ($p): array => [
                'product_id' => $p->id,
                'product_title' => $p->name,
            ]);

        return response()->json(['data' => ['data' => $products]]);
    }
}
