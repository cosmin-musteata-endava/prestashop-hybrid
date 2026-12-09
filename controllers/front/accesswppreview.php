<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

// PrestaShop discovers module front controllers by their global class name.
// phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace
class GlobalPaymentsAccessWpPreviewModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        PrestaShopLogger::addLog(
            'Worldpay Access checkout preview submission rejected: payment processing is not implemented.',
            PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING,
            null,
            'GlobalPayments'
        );
        $this->errors[] = $this->trans(
            'Worldpay Access payments are not available. Please choose another payment method.',
            [],
            'Modules.Globalpayments.Shop'
        );

        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
