<div class="panel">
    <div class="panel-heading"><i class="icon-truck"></i> {l s='Transportistas' mod='restrictshipping'}</div>
    {if !$rs_carriers}
        <div class="alert alert-warning">{l s='No hay transportistas en esta tienda. Crea uno en Transporte > Transportistas.' mod='restrictshipping'}</div>
    {else}
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>{l s='Transportista' mod='restrictshipping'}</th>
                        <th>{l s='Días en que se ofrece' mod='restrictshipping'}</th>
                        <th>{l s='Zonas con días propios' mod='restrictshipping'}</th>
                        <th>{l s='Solo con estas categorías' mod='restrictshipping'}</th>
                        <th>{l s='Ahora (días generales)' mod='restrictshipping'}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    {foreach from=$rs_carriers item=rs_carrier}
                        <tr>
                            <td>
                                <strong>{$rs_carrier.name|escape:'html':'UTF-8'}</strong>
                                {if !$rs_carrier.active}<span class="badge">{l s='Desactivado' mod='restrictshipping'}</span>{/if}
                            </td>
                            <td>{$rs_carrier.days|escape:'html':'UTF-8'}</td>
                            <td>{$rs_carrier.zones|escape:'html':'UTF-8'}</td>
                            <td>{$rs_carrier.categories|escape:'html':'UTF-8'}</td>
                            <td><span class="label {if $rs_carrier.available}label-success{else}label-danger{/if}">{$rs_carrier.status|escape:'html':'UTF-8'}</span></td>
                            <td class="text-right">
                                <a class="btn btn-default" href="{$rs_carrier.url|escape:'html':'UTF-8'}"><i class="icon-pencil"></i> {l s='Configurar' mod='restrictshipping'}</a>
                            </td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
    {/if}
</div>
