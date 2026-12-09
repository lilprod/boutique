import React, { useMemo, useState } from 'react';
import { LuLock, LuPackageOpen, LuPencil, LuPlus, LuPrinter, LuSend, LuTrash2 } from 'react-icons/lu';
import { ApiError, del, post, put } from '../api';
import { useApp } from '../store';
import { t, uniteLabel } from '../i18n';
import { Badge, Empty, Field, Modal, NumInput, PrintRoot, Segmented, SkeletonRows, doPrint, useUI } from '../components/ui';
import { useFetch } from '../lib/useFetch';
import { usePaged } from '../lib/usePaged';
import { fcfa, fmtDate, num } from '../lib/format';
import type { UniteVente } from '../types';

/* Données telles que renvoyées par l'API (snake_case) : cette page les affiche sans les transformer. */
interface Fiche { id: number; nom: string; telephone?: string | null; adresse?: string | null; notes?: string | null; actif: boolean; bons_en_cours?: number }
interface LigneBon { id: number; variante_id: number; unite: UniteVente; quantite: number; quantite_recue: number; prix_achat_pagne: number | null; montant: number; variante?: { coloris: string; produit?: { nom: string } } }
type Statut = 'brouillon' | 'envoye' | 'partiel' | 'recu' | 'annule';
interface Bon { id: number; numero_affiche: string; statut: Statut; date_prevue?: string | null; notes?: string | null; created_at: string; envoye_le?: string | null; recu_le?: string | null; fournisseur?: Fiche; lignes: LigneBon[]; utilisateur?: { nom: string } }

const brut = (x: any) => x as Bon;
const KIND: Record<Statut, 'mute' | 'info' | 'warn' | 'ok' | 'bad'> = { brouillon: 'mute', envoye: 'info', partiel: 'warn', recu: 'ok', annule: 'bad' };
const total = (b: Bon) => b.lignes.reduce((s, l) => s + (l.montant ?? 0), 0);
const libelleLigne = (l: LigneBon) => `${l.variante?.produit?.nom ?? '?'} — ${l.variante?.coloris ?? ''}`;

/** Fournisseurs et bons de commande (administrateur). */
export default function Fournisseurs() {
  const [onglet, setOnglet] = useState<'bons' | 'fiches'>('bons');
  return (
    <>
      <div className="page-head">
        <div><h1>{t('fo.titre')}</h1><p className="muted-p">{t('fo.sousTitre')}</p></div>
        <Segmented label={t('fo.titre')} value={onglet} onChange={setOnglet} options={[{ v: 'bons', label: t('fo.bons') }, { v: 'fiches', label: t('fo.fiches') }]} />
      </div>
      {onglet === 'bons' ? <Bons /> : <Fiches />}
    </>
  );
}

/* ---------- Bons de commande ---------- */

function Bons() {
  const [statut, setStatut] = useState('en_cours');
  const list = usePaged<Bon>('/bons-commande', { statut: statut || undefined }, brut, { perPage: 50 });
  const fiches = useFetch<Fiche[]>('/fournisseurs-fiches');
  const [form, setForm] = useState<Bon | 'new' | null>(null);
  const [sel, setSel] = useState<Bon | null>(null);
  const actifs = (fiches.data ?? []).filter(f => f.actif);

  return (
    <section className="panel">
      <div className="filters">
        <select className="select" value={statut} onChange={e => setStatut(e.target.value)} aria-label={t('stock.statut')}>
          <option value="en_cours">{t('fo.enCours')}</option><option value="">{t('fo.tous')}</option>
          {(['brouillon', 'envoye', 'partiel', 'recu', 'annule'] as Statut[]).map(s => <option key={s} value={s}>{t('fo.s.' + s)}</option>)}
        </select>
        <span className="grow" />
        <button className="btn btn-primary" type="button" disabled={actifs.length === 0} title={actifs.length === 0 ? t('fo.creerFicheDabord') : undefined} onClick={() => setForm('new')}><LuPlus /> {t('fo.nouveauBon')}</button>
      </div>
      {fiches.data && actifs.length === 0 && <p className="hint pad">{t('fo.creerFicheDabord')}</p>}
      <div className="table-wrap">
        <table className="tbl clickable">
          <thead><tr><th>{t('fo.numero')}</th><th>{t('fo.fournisseur')}</th><th>{t('ventes.date')}</th><th>{t('fo.prevu')}</th><th>{t('stock.statut')}</th><th className="r">{t('fo.articles')}</th><th className="r">{t('fo.total')}</th><th className="r">{t('fo.recu')}</th></tr></thead>
          <tbody>
            {list.rows.map(b => {
              const cmd = b.lignes.reduce((s, l) => s + l.quantite, 0);
              const rec = b.lignes.reduce((s, l) => s + l.quantite_recue, 0);
              return (
                <tr key={b.id} onClick={() => setSel(b)} tabIndex={0} onKeyDown={e => { if (e.key === 'Enter') setSel(b); }}>
                  <td className="strong">{b.numero_affiche}</td><td>{b.fournisseur?.nom}</td><td>{fmtDate(b.created_at)}</td><td>{b.date_prevue ? fmtDate(b.date_prevue) : '—'}</td>
                  <td><Badge kind={KIND[b.statut]}>{t('fo.s.' + b.statut)}</Badge></td><td className="r">{b.lignes.length}</td>
                  <td className="r">{fcfa(total(b))}</td><td className="r">{cmd > 0 ? `${Math.round((rec / cmd) * 100)} %` : '—'}</td>
                </tr>
              );
            })}
          </tbody>
        </table>
        {list.loading && list.rows.length === 0 && <SkeletonRows label={t('app.chargement')} />}
        {!list.loading && list.rows.length === 0 && <Empty title={t('fo.aucunBon')} />}
        {list.error && <p className="error pad">{list.error}</p>}
      </div>
      {list.hasMore && <div className="table-foot"><button className="btn btn-sm" disabled={list.loading} onClick={() => void list.more()}>{t('common.voirPlus')}</button></div>}
      {form && <BonForm bon={form === 'new' ? undefined : form} fiches={actifs} onClose={() => setForm(null)} onSaved={b => { setForm(null); setSel(b); void list.reload(); }} />}
      {sel && !form && <BonDetail bon={sel} onClose={() => setSel(null)} onChange={b => { setSel(b); void list.reload(); }} onEdit={() => setForm(sel)} />}
    </section>
  );
}

function BonForm({ bon, fiches, onClose, onSaved }: { bon?: Bon; fiches: Fiche[]; onClose: () => void; onSaved: (b: Bon) => void }) {
  const { db } = useApp();
  const { toast } = useUI();
  const p = db.parametres;
  const unites = (['pagne', 'yard', 'metre'] as UniteVente[]).filter(u => u === 'pagne' || (u === 'yard' ? p.autoriseYard : p.autoriseMetre) || u === p.uniteStock);
  const articles = useMemo(() => db.variantes.map(v => ({ v, p: db.produits.find(x => x.id === v.produitId)! })).filter(a => a.p)
    .sort((a, b) => (a.p.nom + a.v.coloris).localeCompare(b.p.nom + b.v.coloris, 'fr')), [db.variantes, db.produits]);
  const [fournisseurId, setFournisseurId] = useState(String(bon?.fournisseur?.id ?? fiches[0]?.id ?? ''));
  const [datePrevue, setDatePrevue] = useState(bon?.date_prevue ?? '');
  const [notes, setNotes] = useState(bon?.notes ?? '');
  const [lignes, setLignes] = useState<{ variante_id: string; unite: UniteVente; quantite: number; prix_achat_pagne: number }[]>(
    bon?.lignes.map(l => ({ variante_id: String(l.variante_id), unite: l.unite, quantite: l.quantite, prix_achat_pagne: l.prix_achat_pagne ?? 0 })) ?? [],
  );
  const [busy, setBusy] = useState(false);
  const ajouter = () => {
    const a = articles[0];
    if (a) setLignes(ls => [...ls, { variante_id: a.v.id, unite: 'pagne', quantite: 1, prix_achat_pagne: a.p.prixAchatPagne }]);
  };
  const maj = (i: number, ch: Partial<(typeof lignes)[number]>) => setLignes(ls => ls.map((l, k) => (k === i ? { ...l, ...ch } : l)));

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    try {
      const corps = {
        fournisseur_id: Number(fournisseurId), date_prevue: datePrevue || null, notes: notes.trim() || null,
        lignes: lignes.map(l => ({ variante_id: Number(l.variante_id), unite: l.unite, quantite: l.quantite, prix_achat_pagne: l.prix_achat_pagne || null })),
      };
      const r = await (bon ? put<Bon>(`/bons-commande/${bon.id}`, corps) : post<Bon>('/bons-commande', corps));
      toast(bon ? t('fo.bonModifie') : t('fo.bonCree', { n: r.numero_affiche }));
      onSaved(r);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : t('err.inattendue'), 'err');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title={bon ? t('fo.modifierBon', { n: bon.numero_affiche }) : t('fo.nouveauBon')} onClose={onClose} size="lg"
      footer={<><button className="btn" type="button" onClick={onClose}>{t('common.annuler')}</button><button className="btn btn-primary" form="bon-form" type="submit" disabled={busy || lignes.length === 0}>{t('common.enregistrer')}</button></>}>
      <form id="bon-form" className="form-col" onSubmit={submit}>
        <div className="row-2">
          <Field label={t('fo.fournisseur')}>
            <select className="select" value={fournisseurId} onChange={e => setFournisseurId(e.target.value)} required>
              {fiches.map(f => <option key={f.id} value={f.id}>{f.nom}</option>)}
            </select>
          </Field>
          <Field label={t('fo.prevu')}><input className="input" type="date" value={datePrevue} onChange={e => setDatePrevue(e.target.value)} /></Field>
        </div>
        <div className="panel-head tight"><h3>{t('fo.articles')}</h3><button type="button" className="btn btn-sm" onClick={ajouter}><LuPlus /> {t('fo.ajouterArticle')}</button></div>
        {lignes.length === 0 ? <Empty title={t('fo.aucunArticle')} /> : (
          <div className="bon-lignes">
            <div className="bon-ligne bon-head"><span>{t('rap.produit')}</span><span>{t('fo.unite')}</span><span>{t('fo.quantite')}</span><span>{t('stock.prixAchatPagne')}</span><span /></div>
            {lignes.map((l, i) => (
              <div className="bon-ligne" key={i}>
                <select className="select" value={l.variante_id} aria-label={t('rap.produit')} onChange={e => {
                  const a = articles.find(x => x.v.id === e.target.value);
                  maj(i, { variante_id: e.target.value, prix_achat_pagne: a?.p.prixAchatPagne ?? l.prix_achat_pagne });
                }}>
                  {articles.map(a => <option key={a.v.id} value={a.v.id}>{a.p.nom} — {a.v.coloris}</option>)}
                </select>
                <select className="select" value={l.unite} aria-label={t('fo.unite')} onChange={e => maj(i, { unite: e.target.value as UniteVente })}>
                  {unites.map(u => <option key={u} value={u}>{uniteLabel(u, 1)}</option>)}
                </select>
                <NumInput label={t('fo.quantite')} value={l.quantite} onChange={n => maj(i, { quantite: n })} />
                <NumInput label={t('stock.prixAchatPagne')} value={l.prix_achat_pagne} onChange={n => maj(i, { prix_achat_pagne: Math.round(n) })} step={500} />
                <button type="button" className="icon-btn danger" aria-label={t('common.supprimer')} onClick={() => setLignes(ls => ls.filter((_, k) => k !== i))}><LuTrash2 /></button>
              </div>
            ))}
          </div>
        )}
        <Field label={t('fo.notes')}><textarea className="input" rows={2} value={notes} onChange={e => setNotes(e.target.value)} maxLength={500} /></Field>
      </form>
    </Modal>
  );
}

function BonDetail({ bon, onClose, onChange, onEdit }: { bon: Bon; onClose: () => void; onChange: (b: Bon) => void; onEdit: () => void }) {
  const { db } = useApp();
  const { toast, confirm } = useUI();
  const detail = useFetch<Bon>(`/bons-commande/${bon.id}`);
  const b = detail.data ?? bon;
  const [reception, setReception] = useState<Record<number, number> | null>(null);
  const [busy, setBusy] = useState(false);
  const ouvert = ['brouillon', 'envoye', 'partiel'].includes(b.statut);

  const action = async (fn: () => Promise<Bon>, ok: string) => {
    if (busy) return;
    setBusy(true);
    try { const r = await fn(); toast(ok); onChange(r); void detail.reload(); setReception(null); } catch (e) { toast(e instanceof ApiError ? e.message : t('err.inattendue'), 'err'); } finally { setBusy(false); }
  };
  const commencerReception = () => setReception(Object.fromEntries(b.lignes.map(l => [l.id, Math.max(0, l.quantite - l.quantite_recue)])));
  const fermer = async () => {
    const partiel = b.statut === 'partiel';
    if (!(await confirm({ title: partiel ? t('fo.cloturerTitre') : t('fo.annulerTitre'), message: partiel ? t('fo.cloturerMsg') : t('fo.annulerMsg'), confirmLabel: partiel ? t('fo.cloturer') : t('fo.annulerBon'), danger: !partiel }))) return;
    await action(() => post<Bon>(`/bons-commande/${b.id}/fermer`), partiel ? t('fo.clotureOk') : t('fo.annuleOk'));
  };

  return (
    <Modal title={`${b.numero_affiche} · ${b.fournisseur?.nom ?? ''}`} onClose={onClose} size="lg"
      footer={<>
        <button className="btn" type="button" onClick={() => doPrint('A4')}><LuPrinter /> {t('ticket.imprimer')}</button>
        <span className="grow" />
        {b.statut === 'brouillon' && <button className="btn" type="button" onClick={onEdit}><LuPencil /> {t('common.modifier')}</button>}
        {ouvert && <button className="btn" type="button" disabled={busy} onClick={() => void fermer()}><LuLock /> {b.statut === 'partiel' ? t('fo.cloturer') : t('fo.annulerBon')}</button>}
        {b.statut === 'brouillon' && <button className="btn" type="button" disabled={busy} onClick={() => void action(() => post<Bon>(`/bons-commande/${b.id}/envoyer`), t('fo.envoyeOk'))}><LuSend /> {t('fo.marquerEnvoye')}</button>}
        {ouvert && !reception && <button className="btn btn-primary" type="button" onClick={commencerReception}><LuPackageOpen /> {t('fo.receptionner')}</button>}
        {reception && <button className="btn btn-primary" type="button" disabled={busy} onClick={() => void action(() => post<Bon>(`/bons-commande/${b.id}/receptions`, { lignes: Object.entries(reception).map(([id, q]) => ({ ligne_id: Number(id), quantite: q })) }), t('fo.recuOk'))}>{t('fo.validerReception')}</button>}
      </>}>
      <div className="bon-meta">
        <Badge kind={KIND[b.statut]}>{t('fo.s.' + b.statut)}</Badge>
        <span className="muted-s">{t('fo.creeLe', { d: fmtDate(b.created_at) })}{b.date_prevue ? ` · ${t('fo.prevuLe', { d: fmtDate(b.date_prevue) })}` : ''}{b.envoye_le ? ` · ${t('fo.envoyeLe', { d: fmtDate(b.envoye_le) })}` : ''}</span>
      </div>
      {reception && <p className="hint">{t('fo.receptionAide')}</p>}
      <div className="table-wrap">
        <table className="tbl">
          <thead><tr><th>{t('rap.produit')}</th><th className="r">{t('fo.commande')}</th><th className="r">{t('fo.recu')}</th>{reception && <th className="r">{t('fo.recuAujourdhui')}</th>}<th className="r">{t('stock.prixAchatPagne')}</th><th className="r">{t('fo.total')}</th></tr></thead>
          <tbody>
            {b.lignes.map(l => {
              const reste = Math.max(0, l.quantite - l.quantite_recue);
              return (
                <tr key={l.id}>
                  <td className="strong">{libelleLigne(l)}</td>
                  <td className="r">{num(l.quantite)} {uniteLabel(l.unite, l.quantite)}</td>
                  <td className="r">{num(l.quantite_recue)}</td>
                  {reception && <td className="r">{reste > 0 ? <NumInput label={t('fo.recuAujourdhui')} value={reception[l.id] ?? 0} onChange={n => setReception({ ...reception, [l.id]: Math.min(reste, Math.max(0, n)) })} className="sm" /> : '—'}</td>}
                  <td className="r">{l.prix_achat_pagne ? fcfa(l.prix_achat_pagne) : '—'}</td>
                  <td className="r">{fcfa(l.montant)}</td>
                </tr>
              );
            })}
          </tbody>
          <tfoot><tr><td colSpan={reception ? 5 : 4} className="r strong">{t('fo.total')}</td><td className="r strong">{fcfa(total(b))}</td></tr></tfoot>
        </table>
      </div>
      {b.notes && <p className="muted-p">{b.notes}</p>}
      <PrintRoot><BonImprime bon={b} boutique={db.parametres.boutique} adresse={db.parametres.adresse} telephone={db.parametres.telephone} /></PrintRoot>
    </Modal>
  );
}

/** Bon de commande imprimable (A4), à remettre ou envoyer au fournisseur. */
function BonImprime({ bon, boutique, adresse, telephone }: { bon: Bon; boutique: string; adresse: string; telephone: string }) {
  return (
    <div className="ticket a4 bon-print">
      <div className="t-head"><h3>{boutique}</h3><div>{adresse}</div><div>{telephone}</div></div>
      <h2>{t('fo.bonDeCommande')} {bon.numero_affiche}</h2>
      <div className="t-meta">
        <div><strong>{t('fo.fournisseur')} :</strong> {bon.fournisseur?.nom}{bon.fournisseur?.telephone ? ` · ${bon.fournisseur.telephone}` : ''}</div>
        <div>{t('fo.creeLe', { d: fmtDate(bon.created_at) })}{bon.date_prevue ? ` · ${t('fo.prevuLe', { d: fmtDate(bon.date_prevue) })}` : ''}</div>
      </div>
      <table className="tbl">
        <thead><tr><th>{t('rap.produit')}</th><th className="r">{t('fo.quantite')}</th><th className="r">{t('stock.prixAchatPagne')}</th><th className="r">{t('fo.total')}</th></tr></thead>
        <tbody>{bon.lignes.map(l => <tr key={l.id}><td>{libelleLigne(l)}</td><td className="r">{num(l.quantite)} {uniteLabel(l.unite, l.quantite)}</td><td className="r">{l.prix_achat_pagne ? fcfa(l.prix_achat_pagne) : '—'}</td><td className="r">{fcfa(l.montant)}</td></tr>)}</tbody>
        <tfoot><tr><td colSpan={3} className="r strong">{t('fo.total')}</td><td className="r strong">{fcfa(total(bon))}</td></tr></tfoot>
      </table>
      {bon.notes && <p>{bon.notes}</p>}
    </div>
  );
}

/* ---------- Fiches fournisseurs ---------- */

function Fiches() {
  const { toast, confirm } = useUI();
  const list = useFetch<Fiche[]>('/fournisseurs-fiches');
  const [edit, setEdit] = useState<Fiche | 'new' | null>(null);
  const supprimer = async (f: Fiche) => {
    if (!(await confirm({ title: t('fo.supprimerTitre', { nom: f.nom }), message: t('fo.supprimerMsg'), confirmLabel: t('common.supprimer'), danger: true }))) return;
    try { await del(`/fournisseurs-fiches/${f.id}`); toast(t('fo.supprime')); void list.reload(); } catch (e) { toast(e instanceof ApiError ? e.message : t('err.inattendue'), 'err'); }
  };
  return (
    <section className="panel">
      <div className="filters"><span className="grow" /><button className="btn btn-primary" type="button" onClick={() => setEdit('new')}><LuPlus /> {t('fo.nouveauFournisseur')}</button></div>
      {list.loading && !list.data ? <SkeletonRows label={t('app.chargement')} /> : (list.data ?? []).length === 0 ? <Empty title={t('fo.aucunFournisseur')} /> : (
        <div className="table-wrap">
          <table className="tbl">
            <thead><tr><th>{t('clients.nom')}</th><th>{t('clients.telephone')}</th><th>{t('clients.adresse')}</th><th className="r">{t('fo.enCours')}</th><th>{t('stock.statut')}</th><th className="r">{t('common.actions')}</th></tr></thead>
            <tbody>
              {(list.data ?? []).map(f => (
                <tr key={f.id} className={f.actif ? '' : 'struck'}>
                  <td className="strong">{f.nom}{f.notes && <div className="muted-s">{f.notes}</div>}</td><td>{f.telephone || '—'}</td><td>{f.adresse || '—'}</td>
                  <td className="r">{f.bons_en_cours ?? 0}</td><td><Badge kind={f.actif ? 'ok' : 'mute'}>{f.actif ? t('fo.actif') : t('fo.inactif')}</Badge></td>
                  <td className="r nowrap">
                    <button className="icon-btn" title={t('common.modifier')} aria-label={t('common.modifier')} onClick={() => setEdit(f)}><LuPencil /></button>
                    <button className="icon-btn danger" title={t('common.supprimer')} aria-label={t('common.supprimer')} onClick={() => void supprimer(f)}><LuTrash2 /></button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {edit && <FicheForm fiche={edit === 'new' ? undefined : edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); void list.reload(); }} />}
    </section>
  );
}

function FicheForm({ fiche, onClose, onSaved }: { fiche?: Fiche; onClose: () => void; onSaved: () => void }) {
  const { toast } = useUI();
  const [f, setF] = useState({ nom: fiche?.nom ?? '', telephone: fiche?.telephone ?? '', adresse: fiche?.adresse ?? '', notes: fiche?.notes ?? '', actif: fiche?.actif ?? true });
  const [busy, setBusy] = useState(false);
  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    try {
      const corps = { nom: f.nom.trim(), telephone: f.telephone.trim() || null, adresse: f.adresse.trim() || null, notes: f.notes.trim() || null, actif: f.actif };
      await (fiche ? put(`/fournisseurs-fiches/${fiche.id}`, corps) : post('/fournisseurs-fiches', corps));
      toast(t('fo.ficheOk'));
      onSaved();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : t('err.inattendue'), 'err');
    } finally {
      setBusy(false);
    }
  };
  return (
    <Modal title={fiche ? t('fo.modifierFournisseur') : t('fo.nouveauFournisseur')} onClose={onClose} size="sm"
      footer={<><button className="btn" type="button" onClick={onClose}>{t('common.annuler')}</button><button className="btn btn-primary" form="fiche-form" type="submit" disabled={busy}>{t('common.enregistrer')}</button></>}>
      <form id="fiche-form" className="form-col" onSubmit={submit}>
        <Field label={t('clients.nom')}><input className="input" value={f.nom} onChange={e => setF({ ...f, nom: e.target.value })} maxLength={150} required autoFocus /></Field>
        <Field label={t('clients.telephone')}><input className="input" inputMode="tel" value={f.telephone} onChange={e => setF({ ...f, telephone: e.target.value })} maxLength={40} /></Field>
        <Field label={t('clients.adresse')}><input className="input" value={f.adresse} onChange={e => setF({ ...f, adresse: e.target.value })} maxLength={190} /></Field>
        <Field label={t('fo.notes')}><textarea className="input" rows={2} value={f.notes} onChange={e => setF({ ...f, notes: e.target.value })} maxLength={500} /></Field>
        <label className="check"><input type="checkbox" checked={f.actif} onChange={e => setF({ ...f, actif: e.target.checked })} /> {t('fo.actif')}</label>
      </form>
    </Modal>
  );
}
