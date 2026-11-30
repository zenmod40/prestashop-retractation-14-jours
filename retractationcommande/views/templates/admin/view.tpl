{**
 * Vue détaillée d'une demande de rétractation (BO SAV).
 *}
<div class="panel">
  <div class="panel-heading">
    <i class="icon-undo"></i>
    Demande de rétractation <strong>{$rc_request->reference}</strong> (ID interne #{$rc_request->id|intval})
    {if $rc_request->status == 'pending'}<span class="badge badge-warning">À vérifier</span>
    {elseif $rc_request->status == 'accepted'}<span class="badge badge-info">Conforme — procédure envoyée</span>
    {elseif $rc_request->status == 'refused'}<span class="badge badge-danger">Refusée</span>
    {elseif $rc_request->status == 'refunded'}<span class="badge badge-success">Remboursée</span>
    {elseif $rc_request->status == 'closed'}<span class="badge">Classée sans suite</span>{/if}
  </div>

  <div class="row">
    <div class="col-lg-6">
      <h4>Demande</h4>
      <table class="table">
        <tr><td><strong>Déposée le</strong></td><td>{$rc_request->date_add}</td></tr>
        <tr>
          <td><strong>Phase logistique (au dépôt)</strong></td>
          <td>
            {if $rc_request->shipping_phase == 'delivered'}<span class="badge badge-success">Livrée</span>
            {elseif $rc_request->shipping_phase == 'shipped'}<span class="badge badge-info">Expédiée (en cours d'acheminement)</span>
            {else}<span class="badge badge-warning">Non expédiée</span>{/if}
          </td>
        </tr>
        <tr><td><strong>Date de livraison constatée</strong></td><td>{if $rc_request->delivery_date}{$rc_request->delivery_date}{else}<em>non livrée au moment de la demande</em>{/if}</td></tr>
        <tr>
          <td><strong>Date limite légale</strong></td>
          <td>
            {if $rc_request->legal_deadline}
              {$rc_request->legal_deadline}
              <br><small class="text-muted">{$rc_delay_days|intval} jours à compter du lendemain de la livraison, prolongée au 1er jour ouvrable si échéance un samedi, dimanche ou jour férié (art. L221-18 C. conso).</small>
            {else}
              <em>non applicable (commande non livrée — droit ouvert dès la conclusion du contrat)</em>
            {/if}
          </td>
        </tr>
        <tr>
          <td><strong>Déposée dans les délais</strong></td>
          <td>{if $rc_request->within_deadline}<span class="badge badge-success">Oui</span>{else}<span class="badge badge-danger">Non</span>{/if}</td>
        </tr>
        {if $rc_request->message}
          <tr><td><strong>Motif du client</strong></td><td>{$rc_request->message|escape:'html':'UTF-8'|nl2br nofilter}</td></tr>
        {/if}
        {if $rc_request->refusal_reason}
          <tr><td><strong>Motif du refus</strong></td><td>{$rc_request->refusal_reason|escape:'html':'UTF-8'|nl2br nofilter}</td></tr>
        {/if}
        {if $rc_photos|@count}
          <tr>
            <td><strong>Photos du client</strong></td>
            <td>
              <div style="display:flex;gap:8px;flex-wrap:wrap;" id="rc-photo-thumbs">
                {foreach $rc_photos as $purl}
                  <a href="{$purl|escape:'html':'UTF-8'}" class="rc-photo-thumb" title="Agrandir">
                    <img src="{$purl|escape:'html':'UTF-8'}" alt="Photo rétractation" loading="lazy"
                         style="width:90px;height:90px;object-fit:cover;border-radius:6px;border:1px solid #ddd;">
                  </a>
                {/foreach}
              </div>

              <div id="rc-lightbox" class="rc-lightbox" aria-hidden="true">
                <span class="rc-lb-close" title="Fermer">&times;</span>
                <span class="rc-lb-nav rc-lb-prev" title="Précédente">&#10094;</span>
                <img class="rc-lb-img" src="" alt="">
                <span class="rc-lb-nav rc-lb-next" title="Suivante">&#10095;</span>
                <div class="rc-lb-counter"></div>
              </div>
              <style>
                .rc-photo-thumb { cursor: zoom-in; }
                .rc-lightbox { display:none; position:fixed; z-index:100000; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,.85); }
                .rc-lightbox.open { display:block; }
                .rc-lb-img { position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); max-width:90vw; max-height:88vh; border-radius:6px; box-shadow:0 6px 30px rgba(0,0,0,.5); }
                .rc-lb-close { position:absolute; top:14px; right:24px; color:#fff; font-size:40px; line-height:1; cursor:pointer; z-index:2; }
                .rc-lb-nav { position:absolute; top:50%; transform:translateY(-50%); color:#fff; font-size:46px; cursor:pointer; padding:10px 18px; user-select:none; z-index:2; }
                .rc-lb-prev { left:8px; } .rc-lb-next { right:8px; }
                .rc-lb-nav:hover, .rc-lb-close:hover { color:#8fd19e; }
                .rc-lb-counter { position:absolute; bottom:16px; left:50%; transform:translateX(-50%); color:#fff; font-size:13px; background:rgba(0,0,0,.4); padding:4px 10px; border-radius:12px; }
              </style>
              <script>
              (function(){
                var thumbs = [].slice.call(document.querySelectorAll('#rc-photo-thumbs .rc-photo-thumb'));
                var lb = document.getElementById('rc-lightbox');
                if (!thumbs.length || !lb || lb.getAttribute('data-init')) { return; }
                lb.setAttribute('data-init', '1');
                var urls = thumbs.map(function(a){ return a.getAttribute('href'); });
                var img = lb.querySelector('.rc-lb-img'), counter = lb.querySelector('.rc-lb-counter'), cur = 0;
                function show(i){ cur = (i + urls.length) % urls.length; img.src = urls[cur]; counter.textContent = (cur + 1) + ' / ' + urls.length; }
                function openLb(i){ show(i); lb.classList.add('open'); lb.setAttribute('aria-hidden', 'false'); }
                function closeLb(){ lb.classList.remove('open'); lb.setAttribute('aria-hidden', 'true'); img.src = ''; }
                thumbs.forEach(function(a, i){ a.addEventListener('click', function(e){ e.preventDefault(); openLb(i); }); });
                lb.querySelector('.rc-lb-close').addEventListener('click', closeLb);
                lb.querySelector('.rc-lb-prev').addEventListener('click', function(e){ e.stopPropagation(); show(cur - 1); });
                lb.querySelector('.rc-lb-next').addEventListener('click', function(e){ e.stopPropagation(); show(cur + 1); });
                lb.addEventListener('click', function(e){ if (e.target === lb) { closeLb(); } });
                document.addEventListener('keydown', function(e){
                  if (!lb.classList.contains('open')) { return; }
                  if (e.key === 'Escape') { closeLb(); }
                  else if (e.key === 'ArrowLeft') { show(cur - 1); }
                  else if (e.key === 'ArrowRight') { show(cur + 1); }
                });
              })();
              </script>
            </td>
          </tr>
        {/if}
      </table>
    </div>

    <div class="col-lg-6">
      <h4>Commande & client</h4>
      <table class="table">
        {if $rc_order}
          <tr>
            <td><strong>Commande</strong></td>
            <td><a href="{$rc_order_link}" target="_blank">{$rc_order->reference}</a> ({$rc_order->date_add})</td>
          </tr>
          <tr><td><strong>Total payé</strong></td><td>{$rc_order->total_paid_tax_incl}</td></tr>
        {/if}
        {if $rc_customer}
          <tr><td><strong>Client</strong></td><td>{$rc_customer->firstname} {$rc_customer->lastname} ({$rc_customer->email})</td></tr>
        {/if}
        {if $rc_order_return_link}
          <tr>
            <td><strong>Retour natif lié</strong></td>
            <td><a href="{$rc_order_return_link}" target="_blank">Retour #{$rc_request->id_order_return|intval}</a> (SAV &gt; Retours produits)</td>
          </tr>
        {/if}
        {if $rc_pdf_available}
          <tr>
            <td><strong>Accusé de réception</strong></td>
            <td>
              <a class="btn btn-default btn-xs" href="{$rc_current_index}&downloadRetractationPdf=1">
                <i class="icon-file-text"></i> Télécharger le PDF
              </a>
            </td>
          </tr>
        {/if}
      </table>
    </div>
  </div>

  <h4>Produits de la commande</h4>
  <table class="table">
    <thead>
      <tr>
        <th>Qté commandée</th>
        <th>Qté rétractée</th>
        <th>Produit</th>
        <th>Référence</th>
        <th>Exclusion configurée (L221-28)</th>
      </tr>
    </thead>
    <tbody>
      {foreach $rc_products as $product}
        <tr>
          <td>{$product.product_quantity}</td>
          <td>
            {assign var=rqty value=$rc_requested_qty[$product.id_order_detail]|default:0}
            {if $rqty}
              <strong>{$rqty}</strong>
            {else}
              <span class="text-muted">—</span>
            {/if}
          </td>
          <td>{$product.product_name}</td>
          <td>{$product.product_reference|default:'-'}</td>
          <td>
            {if in_array($product.id_order_detail, $rc_excluded_ids)}
              <span class="badge badge-danger">Potentiellement exclu — à vérifier</span>
            {else}
              <span class="badge badge-success">OK</span>
            {/if}
          </td>
        </tr>
      {/foreach}
    </tbody>
  </table>

  <div class="alert alert-info" style="margin-top: 20px;">
    <strong>Points de contrôle SAV :</strong> respect du délai de {$rc_delay_days|intval} jours, exclusions légales
    (sur mesure / personnalisé, périssable, descellé pour hygiène, contenu numérique…
    art. L221-28 C. conso), produits déjà retournés. Le remboursement intégral (produit + livraison
    standard) doit intervenir au plus tard 14 jours après la date de la demande ; il peut être différé jusqu'à la
    récupération du bien ou la preuve de son expédition par le client, la première de ces dates étant retenue (art. L221-24).
  </div>

  {if $rc_request->status == 'pending'}
    <div class="row">
      <div class="col-lg-6">
        <form method="post" action="{$rc_current_index}">
          <button type="submit" name="submitAcceptRetractation" class="btn btn-success">
            <i class="icon-check"></i>
            {if $rc_request->shipping_phase == 'pending'}
              Conforme — annulation avant expédition (aucun retour)
            {else}
              Conforme — envoyer la procédure de retour
            {/if}
          </button>
          {if $rc_request->shipping_phase == 'pending'}
            <p class="help-block">Commande non expédiée au moment de la demande : le client sera informé de l'annulation, aucun retour de produit ne sera demandé. Pensez à bloquer l'expédition et à rembourser depuis la fiche commande.</p>
          {elseif $rc_request->shipping_phase == 'shipped'}
            <p class="help-block">Commande en cours d'acheminement au moment de la demande : le client peut refuser le colis ou le renvoyer. La procédure de retour lui sera envoyée. Le délai de 14 jours ne démarre qu'à la livraison.</p>
          {/if}
        </form>
      </div>
      <div class="col-lg-6">
        <form method="post" action="{$rc_current_index}">
          <div class="form-group">
            <label for="refusal_reason">Motif du refus (communiqué au client)</label>
            <textarea name="refusal_reason" id="refusal_reason" class="form-control" rows="3"></textarea>
          </div>
          <button type="submit" name="submitRefuseRetractation" class="btn btn-danger"
                  onclick="return confirm('Refuser cette demande de rétractation ?');">
            <i class="icon-remove"></i> Refuser la demande
          </button>
        </form>
      </div>
    </div>
    <div class="row" style="margin-top:20px;">
      <div class="col-lg-6">
        <form method="post" action="{$rc_current_index}">
          <div class="form-group">
            <label for="close_note">Le client ne donne pas suite ? Note interne (facultative, jamais envoyée au client)</label>
            <textarea name="close_note" id="close_note" class="form-control" rows="2" placeholder="Ex. : relancé le 12/11, pas de réponse."></textarea>
          </div>
          <button type="submit" name="submitCloseRetractation" class="btn btn-default"
                  onclick="return confirm('Classer cette demande sans suite ? Aucun e-mail ne sera envoyé au client.');">
            <i class="icon-archive"></i> Classer sans suite
          </button>
          <p class="help-block">Aucun e-mail n'est envoyé. Le retour PrestaShop lié est clos, et le client peut déposer une nouvelle demande s'il est encore dans le délai.</p>
        </form>
      </div>
    </div>
  {elseif $rc_request->status == 'accepted'}
    <form method="post" action="{$rc_current_index}">
      <button type="submit" name="submitRefundRetractation" class="btn btn-success"
              onclick="return confirm('Confirmer : produit reçu, contrôlé et remboursé ?');">
        <i class="icon-money"></i> Produit reçu et contrôlé — marquer comme remboursée
      </button>
      <p class="help-block">Le remboursement réel s'effectue depuis la fiche commande (remboursement standard natif).</p>
    </form>
    <div class="row" style="margin-top:20px;">
      <div class="col-lg-6">
        <form method="post" action="{$rc_current_index}">
          <div class="form-group">
            <label for="close_note">Le client ne donne pas suite ? Note interne (facultative, jamais envoyée au client)</label>
            <textarea name="close_note" id="close_note" class="form-control" rows="2" placeholder="Ex. : relancé le 12/11, pas de réponse."></textarea>
          </div>
          <button type="submit" name="submitCloseRetractation" class="btn btn-default"
                  onclick="return confirm('Classer cette demande sans suite ? Aucun e-mail ne sera envoyé au client.');">
            <i class="icon-archive"></i> Classer sans suite
          </button>
          <p class="help-block">Aucun e-mail n'est envoyé. Le retour PrestaShop lié est clos, et le client peut déposer une nouvelle demande s'il est encore dans le délai.</p>
        </form>
      </div>
    </div>
  {/if}
</div>

{if $rc_history|@count}
<div class="panel">
  <div class="panel-heading"><i class="icon-time"></i> Historique de la demande</div>
  <table class="table">
    <thead>
      <tr><th>Date</th><th>Changement</th><th>Par</th><th>Note / motif</th></tr>
    </thead>
    <tbody>
      {foreach $rc_history as $h}
        <tr>
          <td>{$h.date_add|escape:'html':'UTF-8'}</td>
          <td>
            {if $h.status_from == ''}Dépôt de la demande{else}{$rc_status_labels[$h.status_from]|default:$h.status_from|escape:'html':'UTF-8'}{/if}
            &rarr; <strong>{$rc_status_labels[$h.status_to]|default:$h.status_to|escape:'html':'UTF-8'}</strong>
          </td>
          <td>
            {if $h.source == 'front'}Client (espace client)
            {elseif $h.employee}{$h.employee|escape:'html':'UTF-8'}{if $h.source != 'bo'} <small class="text-muted">via {$h.source|escape:'html':'UTF-8'}</small>{/if}
            {else}{$h.source|escape:'html':'UTF-8'}{/if}
          </td>
          <td>{if $h.comment}{$h.comment|escape:'html':'UTF-8'|nl2br nofilter}{else}<span class="text-muted">—</span>{/if}</td>
        </tr>
      {/foreach}
    </tbody>
  </table>
</div>
{/if}
