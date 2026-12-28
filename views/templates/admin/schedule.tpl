<div class="table-responsive">
    <table class="table">
        <thead>
            <tr>
                <th>{l s='Zona' mod='restrictshipping'}</th>
                {foreach from=$rs_day_names item=rs_name}<th>{$rs_name|escape:'html':'UTF-8'}</th>{/foreach}
            </tr>
        </thead>
        <tbody>
            {foreach from=$rs_rows item=rs_row}
                <tr>
                    <td>
                        {if $rs_row.id}
                            <label><input type="checkbox" name="rs_own[{$rs_row.id|intval}]" value="1"{if $rs_row.own} checked="checked"{/if}> {$rs_row.name|escape:'html':'UTF-8'}</label>
                        {else}
                            <strong>{$rs_row.name|escape:'html':'UTF-8'}</strong>
                        {/if}
                    </td>
                    {foreach from=$rs_day_names key=rs_day item=rs_name}
                        <td>
                            <label><input type="checkbox" name="rs_day[{$rs_row.id|intval}][{$rs_day|intval}]" value="1"{if isset($rs_row.days[$rs_day])} checked="checked"{/if}> {l s='Sí' mod='restrictshipping'}</label>
                            <input type="time" class="form-control" style="min-width:95px" name="rs_hour[{$rs_row.id|intval}][{$rs_day|intval}]" value="{if isset($rs_row.days[$rs_day])}{$rs_row.days[$rs_day]|escape:'html':'UTF-8'}{/if}" title="{l s='Hora de corte' mod='restrictshipping'}">
                        </td>
                    {/foreach}
                </tr>
            {/foreach}
        </tbody>
    </table>
</div>
<p class="help-block">
    {l s='Son los días en que el cliente puede hacer el pedido con este transportista. La hora es el corte: a partir de ella ya no se ofrece ese día. Sin hora, vale todo el día.' mod='restrictshipping'}<br>
    {l s='Marca una zona solo si tiene días distintos de los generales. Si la marcas sin ningún día, no se ofrece nunca en esa zona.' mod='restrictshipping'}
</p>
