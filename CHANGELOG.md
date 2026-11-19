<a href="https://github.com/globalpayments" target="_blank">
    <img src="https://avatars.githubusercontent.com/u/25797248?s=200&v=4" alt="Global Payments logo" title="Global Payments" align="right" width="225" />
</a>

# Changelog
## Latest Version ## v2.6.0 (11/19/26)
- GPAPI: Added Cashpresso (APM) support via HPP

## v2.5.2 (11/17/26)
- Various security updates

## v2.5.1 (11/05/26)
- Added translations for German and Czech
- Added AVS data to transactions
- Fixed an issue where payment fields failed to load at Sandbox checkout because of a deprecated Global Payments JS library version.

## v2.5.0 (09/17/26)
- Added Support for Click to Pay APM
- Added support for creating orders for declined, failed payment attempts.

## v2.4.0 (08/27/26)
- Added Support for Genius gateway
- Updated GPAPI JS to function better with one-page checkouts

## v2.3.0 (08/13/26)
- Added Support for eRaty via Hosted Payment Page (HPP)
- Fixed Apm(blik and payu) issue for upgraded JS version
- Improved compatibility with some hosting environments when using GPAPI & HPP

## v2.2.0 (07/30/26)
- Added Support for Visa Installments Payment Plans
- Fixed HPP checkout ignoring "Authorize" setting
- Fixed HPP visa installments error for non-UK&I merchants
- Fixed intermitant bug related to checkout for Javascript selectors
 
## v2.1.5 (07/23/26)
- Improvements to AVS/CVV decline customer-facing error message
- Added Translations for AVS and CVV Rejection Messages
- Fixed duplicate entries of payment in admin order
- Added Visa installments configuration options

## v2.1.4 (06/25/26)
- Added fix for submission Rejection – Smarty Template Compliance Issue
- Shopping cart now properly resets after HPP payment

## v2.1.3 (06/18/26)
- Added fix for PrestaShop Security Certification Issue
- Added Refund Eligibility Tooltip for Asynchronous Payments
- Added fix for Display issues when using HPP with Hummingbird theme on Prestashop 9.1

## v2.1.2 (06/11/26)
### Enhancements:
- Updated the PHP SDK version to 14.1.15
- Added translations for Traditonal and Simplified Chinese

## v2.1.1 (06/04/26)
### Enhancements:
- Added support for AVS and CVV checks via GP API

### Bug Fixes:
- Added fix for PHP compatibility issues

## v2.1.0 (05/14/26)
### Enhancements:
- Added support for DCC(Dynamic currency conversion)
- Security updates to 3DS handling

## v2.0.1 (05/07/26)
- Added fix for HPP redirect issue

## v2.0.0 (04/30/26)
- Added Support for TransIT gateway
- GPAPI: Updates to gateway response header handling
- GPAPI: VISA installments filtering for HPP 
- Fixed a security vulnerability issues

## v1.9.1 (03/26/26)
- Added Support for US and EU GP API endpoint

## v1.9.0 (03/12/26)
- Added Support for Installment Payment Plans for LATAM Market

## v1.8.4 (02/11/26)
- Redone admin JS
- Applied unique Id's to all payment forms
- Improvements to GP API HPP gateway signature validation
- Fixed bug related to order reference text string length greater than GP API will accept

## v1.8.3 (02/05/26)
- Upgraded GlobalPayments.js library to v4.1.17 and centralized version management

## v1.8.2 (01/15/26)
- Added fix for hpp payment method
- Added fix of path for GP-API

## v1.8.1 (12/11/25)
- Fixed bug for HPP Removed Global Payments Logo from success/declined modal

## v1.8.0 (12/04/25)
- Added Hosted Payment Pages to GPAPI
- Improved order status handling for Poland APMs

## v1.7.5 (11/12/25)
- Added 3DS mandate, enables 3D secure authentication automatically in countries where it is a legal requirement.
- Added validation to APM payment methods

## v1.7.4 (10/09/25)
- Fixed bug causing transaction failures when using TransIT gateway
- Includes the missing COF fields while card is being saved

## v1.7.3 (09/18/25)
- Updated support for Prestashop v8.0.0 onwards

## v1.7.2 (08/28/25)
- Fixed 3DS Authentication - 500 Error
- Order status updates for Cancelled order

## v1.7.1 (08/21/25)
- Added Account name mandetory Enhancement
- Improved Order Status Behavior | UI Improvement & Behaviour on checkout page

## v1.7.0 (08/12/25)
- Added DiUI-based APMs: Blik & Bank Select (Poland-only APMs)

## v1.6.6 (04/24/25)
- Added support for Spanish Translations
- Added local js file for 9.0.0 js caching

## v1.6.5 (10/29/24)
- Add the possibility to configure the Transaction Processing Account Name

## v1.6.4 (04/18/24)
- Added French translations

## v1.6.3 (03/19/24)
- Upgraded the Hosted Fields library to the latest version
- Improved the validation messages

## v1.6.2 (02/29/24)
- Unified Payments - added PayPal

## v1.6.1 (02/15/24)
- Merged Sepa and Faster Payments into Bank Payment
- Added sort order for the payment methods

## v1.6.0 (12/05/23)
### Enhancements:
- Unified Payments - added Open Banking (Sepa and Faster Payments)

## v1.5.4 (10/31/23)
### Enhancements:
- Google Pay - made the Allowed Card Auth Methods configurable

## v1.5.3 (09/12/23)
### Enhancements:
- Added the option to enable/disable the 3ds flow

## v1.5.2 (08/08/23)
### Enhancements:
- Added the Card Holder Name in the Google Pay and Apple Pay requests
- Added the Card ID / Order ID in the authorize/charge requests

## v1.5.1 (06/29/23)
### Enhancements:
- Unified Payments - Added Credential Check button

## v1.5.0 (06/15/23)
### Enhancements:
- Unified Payments - Added Buy Now Pay Later

### Bug Fixes:
- Unified Payments - Fixed a bug where the Card Number iframe would not be 100% expanded on Mozilla Firefox

## v1.4.0 (05/23/23)
### Enhancements:
- Unified Payments - Added Click To Pay

## v1.3.1 (04/11/23)
### Enhancements:
- Added PrestaShop 8 compatibility

## v1.3.0 (10/27/22)
### Enhancements:
- Removed 3DS1
- Checkout flow now uses AJAX requests instead of submitting the form

## v1.2.1 (09/29/22)
### Enhancements:
- Unified Payments - added custom hook for Hosted Fields styling
- Unified Payments - increased Merchant Contact Url length to 256
- Unified Payments - send Order Transaction Descriptor in Transaction request
- Updated Settings saving and validation
- Updated Logger

### Bug Fixes:
- Fixed payment method title is displayed instead of id
- Fixed Admin Pay for Order window size

## v1.2.0 (08/09/22)
### Enhancements:
- Added Pay for Order functionality
- Unified Payments - added Card Holder Name for Hosted Fields
- Added Merchant Name option for the Google Pay gateway
- Renamed 'Global Payments Merchant ID' to 'Global Payments Client ID' for the Google Pay gateway

### Bug Fixes:
- Fixed a bug where the 'Save for later use' checkbox would show for guest users
- Fixed a bug where the Hosted Fields would not load when Terms and Conditions would not be enabled

## v1.1.1 (06/07/22)
### Enhancements:
- Add Admin option for Apple Pay button color
- Rename "Unified Commerce Platform" to "Unified Payments"
- Update PHP-SDK to 3.0.5

### Bug Fixes:
- Typo on Apple Pay JS message
- Fix 3DS address state
- Fix error on 3DS js library

## v1.1.0 (04/07/22)
### Enhancements:
- Added support for digital wallets(Apple Pay and Google Pay).
- Added support for multiple gateways
- Added toggle for live/sandbox credentials
- Added author for admin transactions
- Added payment details for orders

## v1.0.0 (08/03/21)
### Enhancements:
- Initial Release.

---
