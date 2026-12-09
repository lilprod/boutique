import React, { useState } from 'react';
import { LuBan, LuPackageCheck, LuSearch, LuUndo2 } from 'react-icons/lu';
import type { Vente } from '../types';
import { useApp } from '../store';
import { ApiError, get, post } from '../api';
import { t, uniteLabel } from '../i18n';
import { Badge, Empty, Field, Modal, NumInput, SkeletonRows, useUI } from '../components/ui';
import { TicketModal } from '../components/TicketModal';
import { texteAnomalie } from '../components/HorsLigne';
import { fcfa, fmtDateTime, num, numeroVente } from '../lib/format';
import { toVente } from '../lib/mappers';
import { useDebounced, usePaged } from '../lib/usePaged';

export default function Ventes() {
  const { user, shopMode, annulerVente } = useApp();
  const { toast } = useUI();
  const admin = user!.role === 'admin' || user!.role === 'boutique_admin' || (user!.role === 'tenant_admin' && shopMode);
  const [q, setQ] = useState('');
  const [statut, setStatut] = useState('');
  const [du, setDu] = useState('');
  const [au, setAu] = useState('');
  const [sel, setSel] = useState<Vente | null>(null);
  const [cancel, setCancel] = useState(false);
  const [retour, setRetour] = useState(false);
  const [motif, setMotif] = useState('');
  const [busy, setBusy] = useState(false);

  // Recherche, statut et dates sont appliqués par le serveur ; un vendeur n'y trouve que ses propres ventes.
  const list = usePaged<Vente>('/ventes', { q: useDebounced(q.trim()), statut, du, au }, toVente);

  /** Réservation entièrement payée : les pagnes mis de côté sont remis au client. */
  const remettre = async () => {
    if (busy || !sel) return;
    setBusy(true);
    try {
      setSel(toVente(await post(`/ventes/${sel.id}/remettre`)));
      toast(t('cpt.remisOk')); void list.reload();
    } catch (e) {
      toast(e instanceof ApiError ? e.message : t('err.inattendue'), 'err');
    } finally {
      setBusy(false);
    }
  };

  const doCancel = async () => {
    if (busy || !sel) return;
    setBusy(true);
    const r = await annulerVente(sel.id, motif);
    setBusy(false);
    if (!r.ok) return toast(r.error!, 'err');
    toast(t('ventes.annuleeOk')); setCancel(false); setMotif('');
    void list.reload();
    try { setSel(toVente(await get(`/ventes/${sel.id}`))); } catch { setSel(null); } // le ticket affiche le tampon « annulé »
  };

  return (
    <>
      <div className="page-head"><div><h1>{t('ventes.titre')}</h1><p className="muted-p">{admin ? t('ventes.sousTitreAdmin') : t('ventes.sousTitreVendeur')}</p></div></div>
      <section className="panel">
        <div className="filters">
          <div className="search"><LuSearch /><input className="input" placeholder={t('ventes.rechercher')} value={q} onChange={e => setQ(e.target.value)} aria-label={t('ventes.rechercher')} /></div>
          <select className="select" value={statut} onChange={e => setStatut(e.target.value)} aria-label={t('stock.statut')}>
            <option value="">{t('ventes.tous')}</option><option value="validee">{t('ventes.validee')}</option><option value="annulee">{t('ventes.annulee')}</option>
          </select>
          <label className="date-filter"><span className="muted-s">{t('ventes.du')}</span><input className="input" type="date" value={du} max={au || undefined} onChange={e => setDu(e.target.value)} aria-label={t('ventes.du')} /></label>
          <label className="date-filter"><span className="muted-s">{t('ventes.au')}</span><input className="input" type="date" value={au} min={du || undefined} onChange={e => setAu(e.target.value)} aria-label={t('ventes.au')} /></label>
        </div>
        <div className="table-wrap">
          <table className="tbl clickable">
            <thead><tr><th>{t('ventes.numero')}</th><th>{t('ventes.date')}</th><th>{t('ventes.vendeur')}</th><th>{t('ventes.client')}</th><th className="r">{t('ventes.articles')}</th><th>{t('ventes.paiement')}</th><th className="r">{t('ventes.total')}</th><th>{t('stock.statut')}</th></tr></thead>
            <tbody>
              {list.rows.map(v => (
                <tr key={v.id} className={v.statut === 'annulee' ? 'struck' : ''} onClick={() => setSel(v)} tabIndex={0} onKeyDown={e => { if (e.key === 'Enter') setSel(v); }}>
                  <td className="strong">{numeroVente(v.numero)}
                    {v.horsLigne && <span className="badge mute hl-badge" title={t('hl.badgeTitre')}>{t('hl.badge')}</span>}
                    {v.anomalies?.length ? <span className="badge warn hl-badge" title={v.anomalies.map(texteAnomalie).join('\n')}>{t('hl.aVerifier')}</span> : null}
                    {v.statut === 'validee' && v.reservation && <span className="badge info hl-badge">{v.retireeLe ? t('cpt.badgeRemise') : t('cpt.badgeResa')}</span>}
                    {v.montantRetourne > 0 && <span className="badge mute hl-badge">{t('ret.badge')}</span>}
                    {v.statut === 'validee' && v.resteDu > 0 && <span className="badge bad hl-badge">{t('cpt.badgeReste', { m: fcfa(v.resteDu) })}</span>}
                  </td><td>{fmtDateTime(v.date)}</td>
                  <td>{v.vendeurNom ?? '—'}</td><td>{v.clientNom ?? '—'}</td>
                  <td className="r">{v.lignes.length}</td><td>{t('pay.' + v.paiement.mode)}</td><td className="r strong">{fcfa(v.total)}</td>
                  <td><Badge kind={v.statut === 'validee' ? 'ok' : 'mute'}>{t('ventes.' + v.statut)}</Badge></td>
                </tr>
              ))}
            </tbody>
          </table>
          {list.error && <div role="alert" className="pad"><p className="error">{list.error}</p><button className="btn btn-sm" onClick={() => void list.reload()}>{t('common.reessayer')}</button></div>}
          {!list.error && list.loading && list.rows.length === 0 && <SkeletonRows label={t('app.chargement')} />}
          {!list.error && !list.loading && list.rows.length === 0 && <Empty title={t('common.aucunResultat')} />}
        </div>
        {list.rows.length > 0 && (
          <div className="table-foot">
            <span>{t('ventes.compte', { n: String(list.rows.length), total: String(list.total) })}</span>
            {list.hasMore && <button className="btn btn-sm" disabled={list.loading} onClick={() => void list.more()}>{t('common.voirPlus')}</button>}
          </div>
        )}
      </section>

      {sel && (
        <TicketModal vente={sel} title={t('ventes.detail', { n: numeroVente(sel.numero) })} onClose={() => { setSel(null); setCancel(false); }}
          lead={sel.horsLigne ? (
            <div className={sel.anomalies?.length ? 'hl-detail warn' : 'hl-detail'}>
              <strong>{t('hl.detailTitre')}</strong>
              {sel.totalEncaisse != null && <div className="muted-s">{t('hl.encaisse', { m: fcfa(sel.totalEncaisse) })}</div>}
              {sel.anomalies?.length ? <ul>{sel.anomalies.map((a, i) => <li key={i}>{texteAnomalie(a)}</li>)}</ul> : <div className="muted-s">{t('hl.sansEcart')}</div>}
            </div>
          ) : undefined}>
          {sel.statut === 'validee' && sel.reservation && !sel.retireeLe && (
            <button className="btn" disabled={busy || sel.resteDu > 0} title={sel.resteDu > 0 ? t('cpt.resteAvantRemise', { m: fcfa(sel.resteDu) }) : undefined} onClick={() => void remettre()}>
              <LuPackageCheck /> {t('cpt.remettre')}
            </button>
          )}
          {admin && sel.statut === 'validee' && sel.lignes.some(l => (l.quantiteRetournee ?? 0) < l.quantite) && <button className="btn" onClick={() => setRetour(true)}><LuUndo2 /> {t('ret.bouton')}</button>}
          {admin && sel.statut === 'validee' && sel.montantRetourne === 0 && <button className="btn btn-danger" onClick={() => setCancel(true)}><LuBan /> {t('ventes.annuler')}</button>}
        </TicketModal>
      )}
      {sel && retour && <RetourModal vente={sel} onClose={() => setRetour(false)} onDone={v => { setSel(v); setRetour(false); void list.reload(); }} />}
      {sel && cancel && (
        <Modal title={t('ventes.annulerTitre', { n: numeroVente(sel.numero) })} size="sm" onClose={() => setCancel(false)}
          footer={<><button className="btn" onClick={() => setCancel(false)}>{t('common.annuler')}</button><button className="btn btn-danger" onClick={doCancel} disabled={busy}>{t('ventes.confirmerAnnulation')}</button></>}>
          <p className="muted-p">{t('ventes.annulerMsg')}</p>
          <Field label={t('ventes.motif')}><input className="input" value={motif} onChange={e => setMotif(e.target.value)} autoFocus /></Field>
        </Modal>
      )}
    </>
  );
}

/**
 * Retour partiel (administrateur) : quantités rendues par article. Le montant est le net encaissé au
 * prorata ; il réduit d'abord ce qui reste dû, le reste est remboursé ou crédité en avoir au client.
 */
function RetourModal({ vente, onClose, onDone }: { vente: Vente; onClose: () => void; onDone: (v: Vente) => void }) {
  const { toast } = useUI();
  const [qte, setQte] = useState<Record<string, number>>({});
  const [dedommagement, setDedommagement] = useState<'remboursement' | 'avoir'>('remboursement');
  const [mode, setMode] = useState(vente.paiement.mode);
  const [motif, setMotif] = useState('');
  const [busy, setBusy] = useState(false);

  // Estimation : la dernière quantité d'une ligne solde exactement son net (calcul fait par le serveur).
  const montant = vente.lignes.reduce((s, l) => s + Math.round(((l.net ?? l.total) * (qte[l.id!] ?? 0)) / l.quantite), 0);
  const dette = Math.min(montant, vente.resteDu);
  const reste = montant - dette;

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    try {
      const r = await post<{ vente: any }>(`/ventes/${vente.id}/retours`, {
        lignes: vente.lignes.filter(l => (qte[l.id!] ?? 0) > 0).map(l => ({ ligne_id: Number(l.id), quantite: qte[l.id!] })),
        dedommagement, mode: dedommagement === 'remboursement' ? mode : null, motif: motif.trim(),
      });
      toast(t('ret.ok', { m: fcfa(montant) }));
      onDone(toVente(r.vente));
    } catch (err) {
      toast(err instanceof ApiError ? err.message : t('err.inattendue'), 'err');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title={t('ret.titre', { n: numeroVente(vente.numero) })} size="md" onClose={onClose}
      footer={<><button className="btn" type="button" onClick={onClose}>{t('common.annuler')}</button><button className="btn btn-primary" form="retour-form" type="submit" disabled={busy || montant <= 0 || !motif.trim()}>{t('ret.valider')}</button></>}>
      <form id="retour-form" className="form-col" onSubmit={submit}>
        <div className="table-wrap">
          <table className="tbl">
            <thead><tr><th>{t('rap.produit')}</th><th className="r">{t('ret.vendu')}</th><th className="r">{t('ret.rendre')}</th></tr></thead>
            <tbody>
              {vente.lignes.map(l => {
                const max = l.quantite - (l.quantiteRetournee ?? 0);
                return (
                  <tr key={l.id}>
                    <td><strong>{l.libelle}</strong><div className="muted-s">{l.coloris}</div></td>
                    <td className="r">{num(l.quantite)} {uniteLabel(l.unite, l.quantite)}{(l.quantiteRetournee ?? 0) > 0 && <div className="muted-s">{t('ret.dejaRendu', { n: num(l.quantiteRetournee!) })}</div>}</td>
                    <td className="r">{max > 0 ? <NumInput label={t('ret.rendre')} value={qte[l.id!] ?? 0} onChange={n => setQte({ ...qte, [l.id!]: Math.min(max, Math.max(0, n)) })} className="sm" /> : '—'}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
        <dl className="totals">
          <div className="grand"><dt>{t('ret.montant')}</dt><dd>{fcfa(montant)}</dd></div>
          {dette > 0 && <div><dt>{t('ret.surDette')}</dt><dd>−{fcfa(dette)}</dd></div>}
        </dl>
        {reste > 0 && (
          <>
            <Field label={t('ret.dedommagement', { m: fcfa(reste) })}>
              <select className="select" value={dedommagement} onChange={e => setDedommagement(e.target.value as 'remboursement' | 'avoir')}>
                <option value="remboursement">{t('ret.remboursement')}</option>
                {vente.clientId && <option value="avoir">{t('ret.avoir', { nom: vente.clientNom ?? '' })}</option>}
              </select>
            </Field>
            {dedommagement === 'remboursement' && (
              <Field label={t('caisse.paiement')}>
                <select className="select" value={mode} onChange={e => setMode(e.target.value as typeof mode)}>
                  {(['especes', 'flooz', 'tmoney', 'carte'] as const).map(m => <option key={m} value={m}>{t('pay.' + m)}</option>)}
                </select>
              </Field>
            )}
          </>
        )}
        <Field label={t('ret.motif')}><input className="input" value={motif} onChange={e => setMotif(e.target.value)} maxLength={190} required /></Field>
        <p className="hint">{t('ret.aide')}</p>
      </form>
    </Modal>
  );
}
