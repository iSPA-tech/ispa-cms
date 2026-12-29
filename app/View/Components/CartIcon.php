<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\View\Components;

use Closure;
use App\Support\Modules\ModuleStatus;
use Exception;
use Illuminate\View\Component;
use Illuminate\Contracts\View\View;
use Cms\Ecommerce\Services\Cart\CartService;

class CartIcon extends Component
{
    /**
     * Create a new component instance.
     */
    public function __construct(
        protected bool $template = false,
    )
    {
        //
    }

    /**
     * Show nothing on a site without Ecommerce: the module may be missing from the code or switched off.
     */
    public function shouldRender(): bool
    {
        return ModuleStatus::isEnabled('Ecommerce');
    }

    /**
     * Get the view / contents that represent the component.
     *
     * @throws Exception
     */
    public function render(): View|Closure|string
    {
        $cartService = new CartService();

        return view(($this->template ? config('ispa-cms.folder') : '') . 'components.cart-icon', [
            'total' => $cartService->getTotalQuantity(),
        ]);
    }
}
