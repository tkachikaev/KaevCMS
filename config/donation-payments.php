<?php

return [
    // Installed payment adapter: activation is controlled only by audited database
    // settings in Donations admin. These static guards are not .env requirements.
    // A trusted deployment can override a guard in code for emergency containment.
    'checkout_enabled' => true,
    'callbacks_enabled' => true,
    'credits_enabled' => true,
    // Staged rollout: enable new bonus quotes only after the player UI is ready.
    // Previously promised bonuses are always settled from their saved order.
    'bonus_quotes_enabled' => false,
];
