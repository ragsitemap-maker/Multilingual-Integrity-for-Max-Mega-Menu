=== Multilingual Integrity for Max Mega Menu ===
Contributors: ragsitemap-maker
Tags: polylang, max mega menu, multilingual, navigation, widgets
Requires at least: 6.5
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Share primary-language Max Mega Menu widgets across strictly verified Polylang translated menus.

== Description ==

Multilingual Integrity for Max Mega Menu lets translated Polylang menus reuse
the primary-language Max Mega Menu Standard and Grid widgets without copying
widget content into every language.

The plugin resolves translated theme locations, proves menu-item identity and
parent relationships, then projects the primary-language widget bindings only
for the current render pass. Posts and taxonomy terms use exact Polylang
translations. Custom Links and other non-translatable items use one unique
matching CSS class beginning with `mimmm-map--`.

No menu item, widget option, or `_megamenu` value is persistently rewritten.
An incomplete or ambiguous pair fails open to the normal upstream menu.

A versioned management index can hide proven translated duplicate widgets from
Appearance > Widgets without deleting their saved assignments. Administrators
select participating base locations and can explicitly revalidate the index.
Stale or unavailable index data never hides controls.

The first verified menu render follows the complete WordPress and Max Mega Menu
pipeline. A later identical anonymous frontend call may reuse the same non-empty
final HTML only within that PHP request. Output containing style, script, or
link tags stays on the native render path; a later resource-free output can
still be reused. Default-language and logged-in requests remain excluded.
No rendered HTML is stored across requests.

This plugin is independently developed and is not affiliated with or endorsed
by Polylang or Max Mega Menu.

== Installation ==

1. Upload and activate the plugin.
2. Confirm that Polylang and Max Mega Menu are active and configured.
3. Open Settings > Multilingual Max Mega.
4. Enable Multilingual widget reuse.
5. Select the base menu locations that should reuse primary-language widgets.
6. Save, review the verification results, and revalidate after repairing menu
   identities or structures.

For Custom Links or other items without a Polylang object translation, add the
same unique CSS class to the corresponding source and translated menu items.
Use the `mimmm-map--` prefix, for example `mimmm-map--products`.

== Frequently Asked Questions ==

= Does the plugin copy or delete widgets? =

No. Runtime projection is request-local, and the management index only changes
which proven duplicate controls are shown on the Widgets screen.

= Can translated menus have a different order? =

Yes. Sibling order and unrelated branches may differ. Every item inside a
participating Mega Menu subtree must still map one-to-one under the translated
counterpart of its source parent.

= What happens when matching or metadata is incomplete? =

That translated menu pair passes through unchanged. The plugin does not guess
by title or URL and does not apply a partial projection.

= Are settings imported from another plugin? =

No. This is an independent product identity with `mimmm_*` state and
`mimmm-map--*` manual keys. Other plugin state is not read, modified, or
deleted.

== Changelog ==

= 1.0.1 =

* Keep menu output containing style, script, or link tags on the native render
  path so one-time resources are not repeated by request-local HTML reuse.
* Allow a later successful resource-free output to be reused without changing
  translated-menu validation or anonymous, non-default-language admission.

= 1.0.0 =

* Established a focused independent plugin for Polylang and Max Mega Menu.
* Preserved strict Standard/Grid projection, request-local output reuse,
  selected-location scope, derived index behavior, and non-destructive
  fail-open handling.
