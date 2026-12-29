# Hotel Reserve design system

Calm and editorial: warm paper, generous space, hairline dividers, one action colour,
and a clear order of dates and rates. Page-specific deviations go in `pages/<page>.md`.

Tokens live in [`frontend/app/globals.css`](../../frontend/app/globals.css); fonts are
loaded in [`frontend/app/layout.tsx`](../../frontend/app/layout.tsx).

## Sources

Guidance from the `ui-ux-pro-max` skill: the "Classic Elegant" type pairing, the
error-summary, inline-validation and error-placement rules, and the focus rules.
Palette, layout and date/rate hierarchy are project decisions. The skill's generated
`--design-system` output (Liquid Glass or lavender, testimonial carousel) was rejected
as off-brand, so do not regenerate this file with `--persist --force`.

## Colour

Contrast is measured on `--paper` / `--surface`. Text needs 4.5:1, control edges 3:1.

| Token | Hex | Contrast | Use |
|---|---|---|---|
| `--paper` | `#f5f1e8` | - | page background |
| `--surface` | `#fffcf6` | - | cards, forms |
| `--tint` | `#ebe6da` | - | selected and emphasised blocks |
| `--ink` | `#1f2421` | 13.98 / 15.39 | text |
| `--muted` | `#565f5a` | 5.86 / 6.45 | secondary text |
| `--primary` | `#1f5c50` | 6.89 / 7.58 | actions, links, focus ring (white on it: 7.76) |
| `--primary-hover` | `#17463d` | 9.41 / 10.36 | hover |
| `--accent` | `#9a4a32` | 5.48 / 6.03 | eyebrows |
| `--danger` | `#9b2c1f` | 6.72 / 7.39 | errors |
| `--border-control` | `#7d847b` | 3.41 / 3.76 | inputs, secondary buttons |
| `--line` | `#d9d4c7` | decorative | dividers, card edges; never a control's only edge |

Light theme only. Never convey status by colour alone.

## Typography

- **Playfair Display** (`--font-display`): headings and headline prices.
- **Inter** (`--font-body`): body, labels, dates, buttons, tables.
- Scale: 14 / 16 / 18 / 24 / 32 / 48px; page titles `clamp(2.75rem, 6vw, 4.5rem)`.
- Body is 16px at line-height 1.6, about 65 characters wide. No text below 14px.
- Prices and dates in tables use tabular numerals.

## Layout and motion

- Spacing steps: 4 / 8 / 16 / 24 / 32 / 48 / 64 / 96.
- Square corners, hairlines instead of card shadows. Shadows only for overlays.
- Targets are at least 44px high.
- Colour transitions of 180ms; none under `prefers-reduced-motion`.
- Check at 375, 768, 1024 and 1440px.

## Focus

`outline: 3px solid var(--primary); outline-offset: 2px` on `:focus-visible`, for every
control. Never remove an outline without a replacement.

## Date and rate hierarchy

1. **Stay dates**, written out ("Tue, Jan 5, 2027 → Thu, Jan 7, 2027").
2. **Total price**, the largest figure, in the display face.
3. **Context:** hotel, room type, nights, rooms.
4. **Nightly rates** on demand, labelled "per room".

Use `formatStayDate`, `formatStayRange` and `formatPrice` from
[`frontend/lib/format.ts`](../../frontend/lib/format.ts). Stay dates are date-only, so
they are formatted in UTC to keep the day stable. Money stays in integer cents.

`basePrice` is called **Base rate**, never "from" or "starting": dynamic pricing can
go below it.

## Forms and validation

- Visible label on every field.
- Validate on blur and on submit; an error clears as soon as the value is valid.
- Inline error under the field, linked with `aria-invalid` and `aria-describedby`.
- Failed submit with one error: focus that field.
- Failed submit with two or more: show
  [`ErrorSummary`](../../frontend/components/ErrorSummary.tsx) at the top of the form,
  focus it, and link each item to its field. Inline errors stay, without `role="alert"`
  while the summary is shown.
- Server and booking errors sit next to their action and say how to recover.
- Set `noValidate` so browser bubbles do not compete with these messages.

Admin forms use the global tokens but do not follow these form rules yet.
