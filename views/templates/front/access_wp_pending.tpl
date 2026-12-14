{extends file='page.tpl'}

{block name='page_title'}
    {l s='Payment status pending' d='Modules.Globalpayments.Shop'}
{/block}

{block name='page_content'}
    <p>{l s='Your payment status is pending verification by the store. Please contact the store before trying to pay again.' d='Modules.Globalpayments.Shop'}</p>
    <p>{l s='Order reference:' d='Modules.Globalpayments.Shop'} {$access_wp_order_reference|escape:'htmlall':'UTF-8'}</p>
{/block}
