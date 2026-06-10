# Gyta BuyBack — Translations

Text domain: `gyta-buyback` · Template: [`gyta-buyback.pot`](gyta-buyback.pot) · 263 strings.

Bundled translations load automatically (Pro build) via the `init`-hooked
`load_plugin_textdomain()` in `gyta-buyback.php`, plus a `load_textdomain_mofile`
filter that prefers these bundled files over any translate.wordpress.org pack.

## Status

| Locale  | Language              | Quality                          | Strings |
|---------|-----------------------|----------------------------------|---------|
| de_DE   | German (Germany)      | Native-quality (formal "Sie")    | 263/263 |
| de_AT   | German (Austria)      | Native-quality — customer deliverable | 263/263 |
| es_ES   | Spanish (Spain)       | AI-assisted — pending native review | 263/263 |
| fr_FR   | French (France)       | AI-assisted — pending native review | 263/263 |
| it_IT   | Italian               | AI-assisted — pending native review | 263/263 |
| pt_BR   | Portuguese (Brazil)   | AI-assisted — pending native review | 263/263 |
| nl_NL   | Dutch                 | AI-assisted — pending native review | 263/263 |
| ru_RU   | Russian               | AI-assisted — pending native review | 263/263 |
| ja      | Japanese              | AI-assisted — pending native review | 263/263 |
| zh_CN   | Chinese (Simplified)  | AI-assisted — pending native review | 263/263 |
| pl_PL   | Polish                | AI-assisted — pending native review | 263/263 |

AI-assisted `.po` files carry a `# NOTE: AI-assisted translation — pending native
review.` header line. Prioritise native review of **email, money, legal, and
order-status** strings before relying on them in production. de_DE/de_AT are
hand-quality and were spot-checked.

## Customer self-editing (Loco Translate)

Customers can adjust wording in **Loco Translate**. Save edits to the **System**
location (`wp-content/languages/loco/plugins/`), *not* "Author" — so changes
survive plugin updates.

## Regenerating

```bash
# 1. Update the POT after string changes (run from plugin root):
wp i18n make-pot . languages/gyta-buyback.pot --domain=gyta-buyback \
  --exclude=freemius,vendor,node_modules,assets/js

# 2. Merge new strings into each locale, keeping existing translations:
for f in languages/gyta-buyback-*.po; do
  msgmerge --update --backup=none "$f" languages/gyta-buyback.pot
done

# 3. Recompile .mo (and .json if/when JS gains translatable strings):
for f in languages/gyta-buyback-*.po; do msgfmt -o "${f%.po}.mo" "$f"; done
wp i18n make-json languages/ --no-purge

# Validate: format strings + completeness
for f in languages/gyta-buyback-*.po; do msgfmt -c --statistics -o /dev/null "$f"; done
```

> Note: the WooCommerce Blocks checkout script (`assets/js/block-payment-methods.js`)
> renders payment titles/descriptions/labels from PHP (already localized), so it
> currently has no JS-side strings — `make-json` produces 0 files. `wp_set_script_translations`
> is wired in `includes/class-wcpti-block-payment-method.php` for any future JS strings.
