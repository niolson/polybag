<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use App\Services\ViewAsRole;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ViewAsRoleController extends Controller
{
    /**
     * Switch the role a dev or demo user views the app as ({@see ViewAsRole}).
     *
     * Going up returns to the page they were on, which the higher role can
     * still open. Going down may land on a page the lower role cannot open, so
     * it starts again at the dashboard.
     */
    public function __invoke(Request $request, Role $role, ViewAsRole $viewAsRole): RedirectResponse
    {
        abort_unless($viewAsRole->isAvailable(), 404);

        /** @var User $user */
        $user = $request->user();

        abort_unless(in_array($role, $viewAsRole->choicesFor($user), true), 403);

        $previous = $user->role;

        $viewAsRole->switchTo($user, $role);

        if ($previous !== null && $role->isAtLeast($previous)) {
            return redirect()->back();
        }

        return redirect(Filament::getUrl());
    }
}
