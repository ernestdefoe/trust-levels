import Alert from 'flarum/common/components/Alert';
import type Mithril from 'mithril';
import { levelName } from '../../../common/levels';
import { t, enabled, defaults } from '../shared';
import type TrustLevelsPage from '../TrustLevelsPage';

/** Reports that hide a post, who counts, who is put on hold, and upheld reports that drop a level. */
export default function spamTab(page: TrustLevelsPage): Mithril.Children {
  const docket = enabled('ernestdefoe-docket');
  const spam = defaults().spam;
  const row = (key: string, params: Record<string, any> = {}) => (
    <div className="Form-group">
      <label>{t(`spam.${key}`, params)}</label>
      {page.num(['spam', key], spam[key], String(t(`spam.${key}`, params)))}
      <p className="helpText">{t(`spam.${key}_help`, params)}</p>
    </div>
  );
  const levelOf = (key: string) => ({ level: levelName(page.get(['spam', key], spam[key])) });

  return (
    <div className="TrustAdmin-spam">
      {!enabled('flarum-flags') ? (
        <Alert type="warning" dismissible={false}>
          {t('spam.needs_flags')}
        </Alert>
      ) : null}
      {docket ? (
        <Alert type="info" dismissible={false}>
          {t('spam.docket')}
        </Alert>
      ) : null}
      {docket ? null : row('flags')}
      {row('flagger_level', levelOf('flagger_level'))}
      {row('silence_up_to', levelOf('silence_up_to'))}
      {enabled('ernestdefoe-gatehouse') ? row('gatehouse_days') : null}
      {row('drop_flags')}
      {signup(page)}
      {watch(page)}
      {sweep(page)}
    </div>
  );
}

/** The daily clear-out: StopForumSpam rechecks and posts left waiting for approval. */
function sweep(page: TrustLevelsPage): Mithril.Children {
  const d = defaults().sweep;
  const antiSpam = enabled('fof-anti-spam');
  const sfsOn = !!page.get(['sweep', 'sfs'], d.sfs);
  const num = (key: string) => (
    <div className="Form-group">
      <label>{t(`spam.sweep.${key}`)}</label>
      {page.num(['sweep', key], d[key], String(t(`spam.sweep.${key}`)))}
      <p className="helpText">{t(`spam.sweep.${key}_help`)}</p>
    </div>
  );

  return [
    <h3>{t('spam.sweep.title')}</h3>,
    <p className="helpText">{t('spam.sweep.intro')}</p>,
    !antiSpam ? (
      <Alert type="warning" dismissible={false}>
        {t('spam.sweep.needs_antispam')}
      </Alert>
    ) : null,
    enabled('flarum-approval') ? num('held_days') : null,
    <div className="Form-group">
      <label className="checkbox">
        <input
          type="checkbox"
          checked={sfsOn}
          disabled={!antiSpam}
          onchange={(e: Event) => page.set(['sweep', 'sfs'], (e.target as HTMLInputElement).checked ? 1 : 0)}
        />
        {t('spam.sweep.sfs')}
      </label>
      <p className="helpText">{t('spam.sweep.sfs_help')}</p>
    </div>,
    sfsOn ? num('sfs_confidence') : null,
  ];
}

/** A watch switch: a checkbox and its help. */
function watchCheck(page: TrustLevelsPage, key: string, params: Record<string, any> = {}, disabled = false): Mithril.Children {
  return (
    <div className="Form-group">
      <label className="checkbox">
        <input
          type="checkbox"
          checked={!!page.get(['watch', key], defaults().watch[key])}
          disabled={disabled}
          onchange={(e: Event) => page.set(['watch', key], (e.target as HTMLInputElement).checked ? 1 : 0)}
        />
        {t(`spam.watch.${key}`, params)}
      </label>
      <p className="helpText">{t(`spam.watch.${key}_help`, params)}</p>
    </div>
  );
}

/** Late-link watch: edits that add links, links in profiles, the AI review on reaching links. */
function watch(page: TrustLevelsPage): Mithril.Children {
  const below = Number(page.get(['watch', 'below'], defaults().watch.below));
  const approval = enabled('flarum-approval');

  return [
    <h3>{t('spam.watch.title')}</h3>,
    <p className="helpText">{t('spam.watch.intro')}</p>,
    <div className="Form-group">
      <label for="TrustAdmin-watchBelow">{t('spam.watch.below')}</label>
      <select
        id="TrustAdmin-watchBelow"
        className="FormControl TrustAdmin-from"
        value={String(below)}
        onchange={(e: Event) => page.set(['watch', 'below'], Number((e.target as HTMLSelectElement).value))}
      >
        {[1, 2, 3, 4].map((l) => (
          <option value={String(l)}>{levelName(l)}</option>
        ))}
      </select>
      <p className="helpText">{t('spam.watch.below_help')}</p>
    </div>,
    !approval ? (
      <Alert type="warning" dismissible={false}>
        {t('spam.watch.needs_approval')}
      </Alert>
    ) : null,
    watchCheck(page, 'edits', {}, !approval),
    watchCheck(page, 'profiles'),
    review(page, below),
  ];
}

/** The AI review on reaching the level that lifts the watch (AI Helper). */
function review(page: TrustLevelsPage, below: number): Mithril.Children {
  const ai = enabled('ernestdefoe-ai-helper');
  const on = ai && !!page.get(['watch', 'review'], defaults().watch.review);

  return [
    !ai ? (
      <Alert type="warning" dismissible={false}>
        {t('spam.watch.review_needs_ai')}
      </Alert>
    ) : null,
    watchCheck(page, 'review', { level: levelName(below) }, !ai),
    on ? (
      <div className="Form-group">
        <label>{t('spam.watch.review_confidence')}</label>
        {page.num(['watch', 'review_confidence'], defaults().watch.review_confidence, String(t('spam.watch.review_confidence')))}
        <p className="helpText">{t('spam.watch.review_confidence_help')}</p>
      </div>
    ) : null,
    on ? watchCheck(page, 'review_hold') : null,
  ];
}

/** Sign-up email check: the domain must take mail, and not be on the admin's lists. */
function signup(page: TrustLevelsPage): Mithril.Children {
  const d = defaults().signup;
  const list = (key: 'blocked' | 'words' | 'allowed') => (
    <div className="Form-group">
      <label for={`TrustAdmin-signup-${key}`}>{t(`spam.signup.${key}`)}</label>
      <textarea
        id={`TrustAdmin-signup-${key}`}
        className="FormControl TrustAdmin-list"
        rows={3}
        value={page.get(['signup', key], d[key])}
        oninput={(e: InputEvent) => page.set(['signup', key], (e.target as HTMLTextAreaElement).value)}
      />
      <p className="helpText">{t(`spam.signup.${key}_help`)}</p>
    </div>
  );

  return [
    <h3>{t('spam.signup.title')}</h3>,
    <p className="helpText">{t('spam.signup.intro')}</p>,
    <div className="Form-group">
      <label className="checkbox">
        <input
          type="checkbox"
          checked={!!page.get(['signup', 'mx'], d.mx)}
          onchange={(e: Event) => page.set(['signup', 'mx'], (e.target as HTMLInputElement).checked ? 1 : 0)}
        />
        {t('spam.signup.mx')}
      </label>
      <p className="helpText">{t('spam.signup.mx_help')}</p>
    </div>,
    list('blocked'),
    list('words'),
    list('allowed'),
  ];
}
