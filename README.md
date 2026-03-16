# Docs to WordPress (BDN Fork) #

**Contributors:** wpdavis, anubisthejackle, dsmacleod

**Tags:** docs,google,google docs,syndication

**Requires at least:** 6.4

**Requires PHP:** 8.1

**Tested up to:** 6.7

**Stable tag:** 2.0.0-bdn

Easily move posts from Google Docs to WordPress. This fork updates the original plugin for modern WordPress/Newspack and adds compatibility with the [BDN Metadata plugin](https://github.com/bangordailynews) for automated Airtable-driven metadata enrichment on import.

## What changed in this fork ##

### Google Drive API v2 → v3 ###
The original plugin used Google Drive API v2, which Google has shut down. This fork migrates all API calls to v3:
- `file->title` → `file->name`
- `exportLinks` → direct `/files/{id}/export` endpoint
- `/files/{id}/children` → `files.list` with `parents` query
- `labels->trashed` → `trashed`
- File moves use `addParents`/`removeParents` query params with PATCH

### BDN Metadata plugin compatibility ###
The `pre_docs_to_wp_insert` filter hook is used by the BDN Metadata plugin to enrich posts with Airtable budget data (category, author, publish date, SEO title, impact tags, story summary block). Several bugs in the original code would have broken this integration:
- `array_filter()` on the post array silently stripped valid falsy values set by downstream filters (e.g. `post_author => 0`)
- `_getWPUser()` was called with wrong arguments, causing a PHP 8 fatal error
- `custom_fields` iteration crashed on null when filters modified the array

### Modern WordPress compatibility ###
- Replaced hand-rolled `_getWPUser()` with `get_user_by()`
- Fixed `default_link_category` → `default_category` (correct option name)
- `wp_insert_post` / `wp_update_post` now use proper branching with `WP_Error` handling instead of relying on return-value tricks that broke in modern WP
- Added null guard for trashed files in the transfer loop

### Performance ###
- Auth token is now cached for the duration of a transfer run instead of being refreshed before every single API call (was causing 30+ redundant token refreshes and `update_option` writes per batch)

### Security ###
- Added nonce verification and `manage_options` capability check on the AJAX settings endpoint
- Sanitized `$_GET['code']` in the OAuth flow
- Added `esc_attr()` on all option value outputs in the settings page

## Description ##
This plugin will grab docs out of a collection in Google Docs, create or update a post in WordPress and then move the doc to a new collection. Google Docs no longer supports xmlrpc, so this is perhaps the easiest way to move content from your Google Docs account to your self-hosted WordPress install.

You can see more details at http://dev.bangordailynews.com/2011/06/16/marrying-google-docs-and-wordpress-or-really-any-cms/

## Installation ##

1. Upload `docs-to-wordpress` to the `/wp-content/plugins/` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Create a [Google App](https://console.developers.google.com/project) for your website.
4. Enter Client ID and Client Secret into settings page.
5. You should be redirected to a Google login page. Grant full permissions.
6. If you wish, activate the extender plugin that removes formatting from Google Docs and removes comments, placing them in a separate meta box
7. To run the plugin, you will need to either activate the included Cron Extender or put code in a separate file and point a cron job to it.

Tara Kerwin has made a helpful installation walkthrough video available at https://youtu.be/oFLjn2VOn-U

### To run using WP CRON ###
Activate the cron extender.

### To run using real cron ###
Create a file to run cron against, and put the following code in it:

```
<?php
include('./wp-load.php');
$docs_to_wp = new Docs_To_WP();
$results = $docs_to_wp->startTransfer();
```

You will need to have a folder to draw the docs from and an optional folder to put the docs in after they've been processed.

First create the folder that you want to store unpublished docs in. This is your "Origin" folder. Next create the folder that you will move converted files to. This is the "Target" folder. If you're using Cron, you're going to want to write stories in a separate folder, and then move them to the Origin folder for publishing, when they're ready.

## Changelog ##

### 2.0.0-bdn ###
BDN fork: Google Drive API v3 migration, BDN Metadata plugin compatibility, modern WordPress fixes, performance improvements, security hardening. See "What changed in this fork" above.

### 1.1 ###
Version bump. Removes anonymous functions, so it can be used as far back as PHP 5.2

### 1.0-beta ###
Update to remove deprecated Google API and use Drive API v2
Updates to code to clean it up, remove extraneous loops.
Added Options page. Changes to make it easier to use.

### 0.4-beta ###
Use HTTPS instead of HTTP, per new Google API spec.

Fix a few bugs with carrying over bold and italic

### 0.3-beta ###
In extend-clean.php, extract the styles and apply them so bolding and italicizing goes through. Also, don't strip heading styles. Props nacin and  Rob Flaherty.

### 0.2-beta ###
Added the cron extender

### 0.1-beta ###
Initial release
