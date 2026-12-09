import React from 'react';
import type { Vente } from '../types';
import { useApp } from '../store';
import { fcfa, fmtDateTime, num, numeroVente } from '../lib/format';
import { referenceProvisoire } from '../lib/horsLigne';
import { t, uniteLabel } from '../i18n';

export function Ticket({ vente, format }: { vente: Vente; format: '80mm' | 'A4' }) {
  const { db } = useApp();
  const p = db.parametres;
  const vendeur = vente.vendeurNom ?? db.users.find(u => u.id === vente.vendeurId)?.nom;
  const client = vente.clientNom; // l'API joint le client à chaque vente
  const rendu = vente.paiement.recu ? vente.paiement.recu - vente.montantPaye : 0;
  return (
    <div className={'ticket ' + (format === 'A4' ? 'a4' : 'w80')}>
      <div className="t-head">
        <h3>{p.boutique}</h3>
        <div>{p.adresse}</div>
        <div>{p.telephone}</div>
      </div>
      <div className="t-meta">
        {vente.horsLigne && !vente.numero
          // Vente hors ligne pas encore reçue : référence provisoire, le numéro est attribué par le serveur à l'envoi.
          ? <div><strong>{t('ticket.numero', { n: referenceProvisoire(vente.uuid!) })}</strong><div>{t('ticket.horsLigne')}</div></div>
          : <div><strong>{t('ticket.numero', { n: numeroVente(vente.numero) })}</strong></div>}
        <div>{fmtDateTime(vente.date)}</div>
        <div>{t('ticket.vendeur')} : {vendeur ?? '—'}</div>
        {client && <div>{t('ticket.client')} : {client}</div>}
      </div>
      {vente.statut === 'annulee' && <div className="t-stamp">{t('ticket.annule')}</div>}
      <div className="t-lines">
        {vente.lignes.map((l, i) => (
          <div className="t-line" key={i}>
            <div className="t-name">{l.libelle} — {l.coloris}</div>
            <div className="t-calc">
              <span>{num(l.quantite)} {uniteLabel(l.unite, l.quantite)} × {fcfa(l.prixUnitaire)}</span>
              <span>{fcfa(l.brut)}</span>
            </div>
            {l.remisePromo > 0 && <div className="t-calc t-disc"><span>{t('ticket.promo', { nom: l.promotionLibelle ?? '' })}</span><span>−{fcfa(l.remisePromo)}</span></div>}
            {l.brut - l.remisePromo > l.total && <div className="t-calc t-disc"><span>{t('ticket.remiseLigne')}</span><span>−{fcfa(l.brut - l.remisePromo - l.total)}</span></div>}
          </div>
        ))}
      </div>
      <div className="t-tot">
        {(vente.remiseMontant > 0 || vente.remisePoints > 0 || vente.lignes.some(l => l.brut > l.total)) && <div><span>{t('ticket.sousTotal')}</span><span>{fcfa(vente.sousTotal)}</span></div>}
        {vente.remiseMontant > 0 && <div><span>{t('ticket.remise')}</span><span>−{fcfa(vente.remiseMontant)}</span></div>}
        {vente.remisePoints > 0 && <div><span>{t('fid.remise')} ({t('fid.utilises', { n: num(vente.pointsUtilises) })})</span><span>−{fcfa(vente.remisePoints)}</span></div>}
        <div className="t-grand"><span>{t('ticket.total')}</span><span>{fcfa(vente.total)}</span></div>
        {vente.avoirUtilise > 0 && <div><span>{t('cpt.avoirUtilise')}</span><span>−{fcfa(vente.avoirUtilise)}</span></div>}
        {vente.montantPaye !== vente.total && <div><span>{t('cpt.paye')}</span><span>{fcfa(vente.montantPaye)}</span></div>}
        {vente.creditAccorde > 0 && <div className="t-strong"><span>{vente.reservation ? t('cpt.resteResa') : t('cpt.resteCredit')}</span><span>{fcfa(vente.resteDu)}</span></div>}
        <div><span>{t('ticket.paiement')}</span><span>{t('pay.' + vente.paiement.mode)}</span></div>
        {vente.paiement.reference && <div><span>{t('ticket.reference')}</span><span>{vente.paiement.reference}</span></div>}
        {vente.paiement.recu ? <><div><span>{t('ticket.recu')}</span><span>{fcfa(vente.paiement.recu)}</span></div><div><span>{t('ticket.rendu')}</span><span>{fcfa(Math.max(0, rendu))}</span></div></> : null}
        {vente.pointsGagnes > 0 && <div><span>{t('fid.gagnes')}</span><span>+{num(vente.pointsGagnes)}</span></div>}
      </div>
      {vente.retours.length > 0 && (
        <div className="t-tot t-retours">
          {vente.retours.map(r => (
            <div key={r.id}><span>{t('ret.ticket', { d: fmtDateTime(r.date) })}</span><span>−{fcfa(r.montant)}</span></div>
          ))}
        </div>
      )}
      {vente.reservation && <div className="t-note">{vente.retireeLe ? t('cpt.resaRemise', { d: fmtDateTime(vente.retireeLe) }) : t('cpt.resaTicket')}</div>}
      <div className="t-foot">{p.messageTicket}</div>
    </div>
  );
}
