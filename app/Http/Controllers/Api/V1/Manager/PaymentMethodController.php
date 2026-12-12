<?php

namespace App\Http\Controllers\Api\V1\Manager;

use App\Http\Controllers\Api\V1\Owner\PaymentMethodController as OwnerPaymentMethodController;

/**
 * Manager-facing payment-method management.
 *
 * Identical surface to the owner's endpoints, served under the manager
 * prefix so branch managers can manage the same methods:
 *   GET    /manager/payment-methods                 → all methods, ordered
 *   POST   /manager/payment-methods                 → create a custom method
 *   PUT    /manager/payment-methods/{paymentMethod} → rename / toggle
 *   DELETE /manager/payment-methods/{paymentMethod} → remove a custom method
 *
 * System methods (ClickPesa) can only have `is_active` changed — their
 * name and description are immutable and they can never be deleted.
 */
class PaymentMethodController extends OwnerPaymentMethodController {}
