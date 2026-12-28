{* Aviso al cliente. $rs_mode: none (no queda ninguno), some (quedan otros) o product (ficha) *}
<div class="restrictshipping-notice alert {if $rs_mode == 'none'}alert-danger{else}alert-info{/if}">
    <p class="restrictshipping-title">
        {if $rs_mode == 'none'}{l s='Ahora mismo no hay ningún transportista disponible para tu pedido' mod='restrictshipping'}{elseif $rs_mode == 'product'}{l s='Envíos no disponibles ahora para este producto' mod='restrictshipping'}{else}{l s='Algunos transportistas no están disponibles ahora' mod='restrictshipping'}{/if}
    </p>
    <ul>
        {foreach from=$rs_lines item=rs_line}
            <li>{$rs_line|escape:'html':'UTF-8'}</li>
        {/foreach}
    </ul>
</div>
