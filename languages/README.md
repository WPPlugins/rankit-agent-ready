# Translations: Rankit Agent Ready

Text domain: `rankit-agent-ready`

## Files

- `rankit-agent-ready.pot`: translation template, generated from the source code.
- `rankit-agent-ready-fr_FR.po` / `.mo`: French (France).
- `rankit-agent-ready-en_US.po` / `.mo`: English (United States).

The plugin's source strings are written mostly in French. Both bundled files are
complete: `fr_FR` also covers the few source strings written in English, and
`en_US` covers every French source string.

## How they are loaded

On `init`, the plugin loads its bundled file with `load_textdomain()`:

- French locales (`fr_*`) use `rankit-agent-ready-fr_FR`;
- every other locale falls back to `rankit-agent-ready-en_US`;
- if an official language pack from translate.wordpress.org exists in
  `wp-content/languages/plugins/`, the bundled files are skipped and the
  community translation is used.

## Regenerating after a code change

```bash
wp i18n make-pot . languages/rankit-agent-ready.pot --domain=rankit-agent-ready --exclude=vendor_prefixed,assets,languages --skip-js
wp i18n update-po languages/rankit-agent-ready.pot languages/
# translate the new entries (Poedit or any PO editor), then:
wp i18n make-mo languages/
```
