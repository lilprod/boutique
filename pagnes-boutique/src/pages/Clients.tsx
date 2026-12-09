import React, { useState } from 'react';
import { LuGift, LuPencil, LuPlus, LuSearch, LuTrash2, LuWallet } from 'react-icons/lu';
import { ApiError, post, put } from '../api';
import type { Client } from '../types';
import { useApp } from '../store';
import { t } from '../i18n';
import { Badge, Empty, Field, Modal, NumInput, SkeletonRows, useUI } from '../components/ui';
import { ClientForm } from '../components/ClientForm';
import { toClient, toMouvementPoints } from '../lib/mappers';
import { useDebounced, usePaged } from '../lib/usePaged';
import { useFetch } from '../lib/useFetch';
import { cls, fcfa, fmtDate, fmtDateTime, num, numeroVente } from '../lib/format';

export default function Clients() {
  const { db, user, shopMode, deleteClient } = useApp();
  const { toast, confirm } = useUI();
  const admin = user!.role === 'admin' || user!.role === 'boutique_admin' || (user!.role === 'tenant_admin' && shopMode);
  const [q, setQ] = useState('');
  const [edit, setEdit] = useState<Client | 'new' | null>(null);
  const [pointsDe, setPointsDe] = useState<Client | null>(null);
  const [compteDe, setCompteDe] = useState<Client | null>(null);
  const [dette, setDette] = useState(false); // « Qui me doit ? »
  const fidelite = db.parametres.fideliteActive;

  // Recherche et tri par l'API (nom, téléphone, adresse), 50 clients par page.
  // Nombre d'achats, montant dépensé et dernier achat : calculés par l'API sur les ventes validées.
  const qDeb = useDebounced(q.trim(), 300);
  const list = usePaged('/clients', { q: qDeb, dette: dette ? '1' : undefined }, toClient, { perPage: 50 });
  const rows = list.rows.map(c => ({ c, n: c.achats ?? 0, total: c.depense ?? 0, last: c.derniereVente }));

  const remove = async (c: Client) => {
    if (!(await confirm({ title: t('clients.supprimerTitre'), message: t('clients.supprimerMsg', { nom: c.nom }), confirmLabel: t('common.supprimer'), danger: true }))) return;
    const r = await deleteClient(c.id);
    if (!r.ok) return toast(r.error!, 'err');
    toast(t('clients.supprime')); void list.reload();
  };

  return (
    <>
      <div className="page-head">
        <div><h1>{t('clients.titre')}</h1><p className="muted-p">{t('clients.sousTitre')}</p></div>
        <button className="btn btn-primary" onClick={() => setEdit('new')}><LuPlus /> {t('clients.nouveau')}</button>
      </div>
      <section className="panel">
        <div className="filters"><div className="search"><LuSearch /><input className="input" placeholder={t('clients.rechercher')} value={q} onChange={e => setQ(e.target.value)} aria-label={t('clients.rechercher')} /></div>
          <label className="check"><input type="checkbox" checked={dette} onChange={e => setDette(e.target.checked)} /> {t('cpt.quiDoit')}</label></div>
        <div className="table-wrap">
          <table className="tbl">
            <thead><tr><th>{t('clients.nom')}</th><th>{t('clients.telephone')}</th><th>{t('clients.adresse')}</th><th className="r">{t('clients.achats')}</th><th className="r">{t('clients.depense')}</th><th>{t('clients.dernier')}</th><th className="r">{t('cpt.colonne')}</th>{fidelite && <th className="r">{t('fid.colonne')}</th>}<th className="r">{t('common.actions')}</th></tr></thead>
            <tbody>
              {rows.map(({ c, n, total, last }) => (
                <tr key={c.id}>
                  <td className="strong">{c.nom}</td><td>{c.telephone || '—'}</td><td>{c.adresse || '—'}</td>
                  <td className="r">{n}</td><td className="r">{fcfa(total)}</td><td>{last ? fmtDate(last) : '—'}</td>
                  <td className="r">
                    <button className={cls('link points-link', c.solde < 0 && 'red', c.solde > 0 && 'green')} onClick={() => setCompteDe(c)} title={t('cpt.titre')}>
                      <LuWallet /> {c.solde < 0 ? t('cpt.doit', { m: fcfa(-c.solde) }) : c.solde > 0 ? t('cpt.avoirDe', { m: fcfa(c.solde) }) : '—'}
                    </button>
                  </td>
                  {fidelite && (
                    <td className="r">
                      <button className={cls('link points-link', c.points < 0 && 'red')} onClick={() => setPointsDe(c)} title={t('fid.historique')}><LuGift /> {num(c.points)}</button>
                    </td>
                  )}
                  <td className="r nowrap">
                    <button className="icon-btn" title={t('common.modifier')} aria-label={t('common.modifier')} onClick={() => setEdit(c)}><LuPencil /></button>
                    {admin && <button className="icon-btn danger" title={t('common.supprimer')} aria-label={t('common.supprimer')} onClick={() => remove(c)}><LuTrash2 /></button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {list.loading && rows.length === 0 ? <SkeletonRows rows={4} label={t('app.chargement')} />
            : list.error ? <Empty title={list.error} />
            : rows.length === 0 && <Empty title={t('common.aucunResultat')} />}
        </div>
        <div className="table-foot">
          {t('clients.compte', { n: String(list.total) })}
          {list.hasMore && <button className="btn btn-sm" type="button" disabled={list.loading} onClick={() => void list.more()}>{t('common.voirPlus')}</button>}
        </div>
      </section>
      {edit && <ClientForm client={edit === 'new' ? undefined : edit} onClose={() => setEdit(null)} onSaved={() => void list.reload()} />}
      {compteDe && <CompteModal client={compteDe} admin={admin} onChange={() => void list.reload()} onClose={() => setCompteDe(null)} />}
      {pointsDe && <PointsModal client={pointsDe} admin={admin} onChange={() => void list.reload()} onClose={() => setPointsDe(null)} />}
    </>
  );
}

/** Solde, historique des points et, pour l'administrateur, ajout ou retrait manuel avec motif. */
function PointsModal({ client, admin, onChange, onClose }: { client: Client; admin: boolean; onChange: () => void; onClose: () => void }) {
  const { ajusterPoints } = useApp();
  const { toast } = useUI();
  const h = useFetch<{ solde: number; mouvements: any[] }>(`/clients/${client.id}/points`);
  const mouvements = (h.data?.mouvements ?? []).map(toMouvementPoints);
  const solde = h.data?.solde ?? client.points; // solde relu dans l'API après chaque ajustement
  const [points, setPoints] = useState('');
  const [motif, setMotif] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    const r = await ajusterPoints(client.id, Number(points), motif);
    setBusy(false);
    if (!r.ok) return toast(r.error!, 'err');
    toast(t('fid.ajusteOk')); setPoints(''); setMotif(''); void h.reload(); onChange();
  };

  return (
    <Modal title={`${t('fid.historique')} · ${client.nom}`} onClose={onClose}>
      <div className="fid-box"><div className="fid-solde"><LuGift /><strong className={cls(solde < 0 && 'red')}>{t('fid.solde', { n: num(solde) })}</strong></div></div>
      {solde < 0 && <p className="hint">{t('fid.negatif')}</p>}
      {admin && (
        <form className="fid-ajust" onSubmit={submit}>
          <span className="field-label">{t('fid.ajuster')}</span>
          <div className="row-2">
            <input className="input num" inputMode="numeric" value={points} onChange={e => setPoints(e.target.value.replace(/[^\d-]/g, ''))} placeholder={t('fid.points')} aria-label={t('fid.points')} required />
            <input className="input" value={motif} onChange={e => setMotif(e.target.value)} placeholder={t('fid.motifEx')} aria-label={t('fid.motif')} maxLength={190} required />
          </div>
          <div><button className="btn btn-sm btn-primary" type="submit" disabled={busy}>{t('common.enregistrer')}</button></div>
        </form>
      )}
      {h.loading && !h.data ? <SkeletonRows rows={3} label={t('app.chargement')} /> : mouvements.length === 0 ? <Empty title={t('fid.aucunMouvement')} /> : (
        <div className="table-wrap">
          <table className="tbl">
            <thead><tr><th>{t('ventes.date')}</th><th>{t('stock.typeMouvement')}</th><th className="r">{t('fid.colonne')}</th><th>{t('stock.detail')}</th></tr></thead>
            <tbody>
              {mouvements.map(m => (
                <tr key={m.id}>
                  <td className="nowrap">{fmtDateTime(m.date)}</td>
                  <td><Badge kind={m.points > 0 ? 'ok' : m.type === 'expiration' ? 'mute' : 'warn'}>{t('fid.t.' + m.type)}</Badge></td>
                  <td className={cls('r strong', m.points < 0 ? 'red' : 'green')}>{m.points > 0 ? '+' : ''}{num(m.points)}</td>
                  <td className="muted-s">{m.motif}{m.userNom ? ` · ${m.userNom}` : ''}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  );
}

/**
 * Compte du client : solde (dette ou avoir), plafond de crédit, ventes qui restent à payer, règlement
 * (vendeur ou administrateur) et, pour l'administrateur, plafond et ajustement manuel ; historique.
 */
function CompteModal({ client, admin, onChange, onClose }: { client: Client; admin: boolean; onChange: () => void; onClose: () => void }) {
  const { toast } = useUI();
  const c = useFetch<{ solde: number; dette: number; avoir: number; plafond_credit: number; ventes_a_payer: any[]; operations: any[] }>(`/clients/${client.id}/compte`);
  const [montant, setMontant] = useState(0);
  const [mode, setMode] = useState('especes');
  const [reference, setReference] = useState('');
  const [venteId, setVenteId] = useState('');
  const [plafond, setPlafond] = useState<number | null>(null);
  const [ajust, setAjust] = useState('');
  const [motif, setMotif] = useState('');
  const [busy, setBusy] = useState(false);
  const d = c.data;

  const action = async (fn: () => Promise<unknown>, ok: string) => {
    if (busy) return;
    setBusy(true);
    try { await fn(); toast(ok); void c.reload(); onChange(); return true; } catch (e) { toast(e instanceof ApiError ? e.message : t('err.inattendue'), 'err'); return false; } finally { setBusy(false); }
  };
  const regler = async (e: React.FormEvent) => {
    e.preventDefault();
    const ok = await action(() => post(`/clients/${client.id}/reglements`, { montant: Math.round(montant), mode, reference: reference.trim() || null, vente_id: venteId ? Number(venteId) : null }), t('cpt.regleOk'));
    if (ok) { setMontant(0); setReference(''); setVenteId(''); }
  };
  const ajuster = async (e: React.FormEvent) => {
    e.preventDefault();
    const ok = await action(() => post(`/clients/${client.id}/compte`, { montant: Number(ajust), motif: motif.trim() }), t('cpt.ajusteOk'));
    if (ok) { setAjust(''); setMotif(''); }
  };

  return (
    <Modal title={`${t('cpt.titre')} · ${client.nom}`} onClose={onClose} size="lg">
      {c.loading && !d ? <SkeletonRows rows={3} label={t('app.chargement')} /> : c.error ? <p className="error">{c.error}</p> : d && (
        <div className="compte">
          <div className="compte-chiffres">
            <div><span className="kpi-l">{d.solde < 0 ? t('cpt.dette') : t('cpt.avoir')}</span><strong className={cls('kpi-v', d.solde < 0 ? 'red' : d.solde > 0 ? 'green' : '')}>{fcfa(Math.abs(d.solde))}</strong></div>
            <div>
              <span className="kpi-l">{t('cpt.plafond')}</span>
              {admin ? (
                <div className="row-actions">
                  <NumInput label={t('cpt.plafond')} value={plafond ?? d.plafond_credit} onChange={setPlafond} step={5000} className="sm" />
                  {plafond !== null && plafond !== d.plafond_credit && <button className="btn btn-sm" type="button" disabled={busy} onClick={() => void action(() => put(`/clients/${client.id}/plafond`, { plafond_credit: Math.round(plafond) }), t('cpt.plafondOk')).then(ok => ok && setPlafond(null))}>{t('common.enregistrer')}</button>}
                </div>
              ) : <strong className="kpi-v">{fcfa(d.plafond_credit)}</strong>}
              <span className="muted-s">{t('cpt.plafondAide')}</span>
            </div>
          </div>

          {d.ventes_a_payer.length > 0 && (
            <>
              <h3>{t('cpt.aPayer')}</h3>
              <ul className="compte-ventes">
                {d.ventes_a_payer.map(v => <li key={v.id}><strong>{numeroVente(v.numero)}</strong> · {fmtDate(v.created_at)} · {v.reservation ? t('cpt.badgeResa') : t('cpt.credit')} <span className="grow" /> {t('cpt.badgeReste', { m: fcfa(v.reste_du) })}</li>)}
              </ul>
              <form className="compte-form" onSubmit={regler}>
                <h3>{t('cpt.encaisser')}</h3>
                <div className="row-2">
                  <Field label={t('cpt.montant')}><NumInput label={t('cpt.montant')} value={montant} onChange={setMontant} step={1000} /></Field>
                  <Field label={t('caisse.paiement')}>
                    <select className="select" value={mode} onChange={e => setMode(e.target.value)}>
                      {['especes', 'flooz', 'tmoney', 'carte'].map(m => <option key={m} value={m}>{t('pay.' + m)}</option>)}
                    </select>
                  </Field>
                </div>
                <div className="row-2">
                  {(mode === 'flooz' || mode === 'tmoney') && <Field label={t('caisse.reference')}><input className="input" value={reference} onChange={e => setReference(e.target.value)} required /></Field>}
                  <Field label={t('cpt.surVente')}>
                    <select className="select" value={venteId} onChange={e => setVenteId(e.target.value)}>
                      <option value="">{t('cpt.plusAnciennes')}</option>
                      {d.ventes_a_payer.map(v => <option key={v.id} value={v.id}>{numeroVente(v.numero)} · {fcfa(v.reste_du)}</option>)}
                    </select>
                  </Field>
                </div>
                <div><button className="btn btn-primary btn-sm" type="submit" disabled={busy || montant <= 0}>{t('cpt.enregistrerReglement')}</button></div>
              </form>
            </>
          )}

          {admin && (
            <form className="compte-form" onSubmit={ajuster}>
              <h3>{t('cpt.ajuster')}</h3>
              <p className="hint">{t('cpt.ajusterAide')}</p>
              <div className="row-2">
                <input className="input num" inputMode="numeric" value={ajust} onChange={e => setAjust(e.target.value.replace(/[^\d-]/g, ''))} placeholder={t('cpt.montantSigne')} aria-label={t('cpt.montantSigne')} required />
                <input className="input" value={motif} onChange={e => setMotif(e.target.value)} placeholder={t('fid.motifEx')} aria-label={t('fid.motif')} maxLength={190} required />
              </div>
              <div><button className="btn btn-sm" type="submit" disabled={busy}>{t('common.enregistrer')}</button></div>
            </form>
          )}

          <h3>{t('cpt.historique')}</h3>
          {d.operations.length === 0 ? <Empty title={t('cpt.aucuneOperation')} /> : (
            <div className="table-wrap">
              <table className="tbl">
                <thead><tr><th>{t('ventes.date')}</th><th>{t('stock.typeMouvement')}</th><th className="r">{t('cpt.montant')}</th><th className="r">{t('cpt.soldeApres')}</th><th>{t('stock.detail')}</th></tr></thead>
                <tbody>
                  {d.operations.map(o => (
                    <tr key={o.id}>
                      <td className="nowrap">{fmtDateTime(o.created_at)}</td>
                      <td><Badge kind={o.montant > 0 ? 'ok' : 'warn'}>{t('cpt.t.' + o.type)}</Badge></td>
                      <td className={cls('r strong', o.montant < 0 ? 'red' : 'green')}>{o.montant > 0 ? '+' : ''}{fcfa(o.montant)}</td>
                      <td className="r">{fcfa(o.solde_apres)}</td>
                      <td className="muted-s">{o.motif}{o.paiement_mode ? ` · ${t('pay.' + o.paiement_mode)}` : ''}{o.reference ? ` · ${o.reference}` : ''}{o.utilisateur?.nom ? ` · ${o.utilisateur.nom}` : ''}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </Modal>
  );
}
