{**
 * Encart en tête de la fiche commande du back-office (displayAdminOrderTop,
 * displayAdminOrder sous PS 1.7.6) : demandes de rétractation de la commande.
 * Lecture seule, les gestes SAV restent dans la fiche de la demande.
 *}
<div class="alert {if $rc_has_active}alert-warning{else}alert-info{/if} rc-admin-order">
  <p><strong>{if $rc_has_active}Rétractation en cours sur cette commande{else}Rétractation sur cette commande{/if}</strong></p>
  {foreach $rc_requests as $rc}
    <p>
      <strong>{$rc.reference|escape:'html':'UTF-8'}</strong> : {$rc.status_label|escape:'html':'UTF-8'}.
      Déposée le {$rc.date_add|escape:'html':'UTF-8'}{if $rc.deadline}, délai légal jusqu'au {$rc.deadline|escape:'html':'UTF-8'}{/if}.
      <a href="{$rc.link|escape:'html':'UTF-8'}">Ouvrir la demande</a>
      {if $rc.not_shipped}<br><strong>Commande non expédiée au moment de la demande : ne pas l'expédier.</strong>{/if}
      {if $rc.note}<br>Dernière note : {$rc.note|escape:'html':'UTF-8'}{/if}
    </p>
  {/foreach}
</div>
