{* FeatherPanel client area panel *}
<div class="panel card panel-default mb-3">
    <div class="panel-heading card-header"><h3 class="panel-title card-title m-0">{if $fp_type eq 'vds'}VDS{elseif $fp_type eq 'webspace'}Web Hosting{else}Game Server{/if}</h3></div>
    <div class="panel-body card-body">
        <table class="table table-sm mb-3">
            {foreach from=$fp_rows key=label item=value}
                <tr><th style="width:35%">{$label|escape}</th><td>{$value|escape}</td></tr>
            {/foreach}
        </table>
        {if $fp_ready}
            <a class="btn btn-primary" href="clientarea.php?action=productdetails&amp;id={$fp_serviceid}&amp;dosinglesignon=1" target="_blank" rel="noopener">Open in FeatherPanel</a>
        {else}
            <p class="text-muted mb-0">Your service is being set up. This page updates once it is ready.</p>
        {/if}
    </div>
</div>
