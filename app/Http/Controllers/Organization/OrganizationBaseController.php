<?php

declare(strict_types=1);

namespace App\Http\Controllers\Organization;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpdesk\Concerns\HelpdeskResponses;

/**
 * Staff-only organisations (admin SPA at /organizations*, Faveo Helpdesk at /v3/organizations*).
 * Never reachable by clients: auth + admin here, and nothing in the client panel calls it.
 */
abstract class OrganizationBaseController extends Controller
{
    use HelpdeskResponses;

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('admin');
    }
}
