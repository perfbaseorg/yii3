# Changelog

All notable changes to `perfbase/yii3` will be documented in this file.

## 1.4.1 (2026-12-31)

- HTTP traces now hold the rendering of the view. Yii renders it after all middleware, so it was missing from the trace and from its duration. Yii's `ContentLengthMiddleware` is no longer needed for this.
- A request whose view throws an exception now has the exception in its trace, and no longer the status code 200.

## 1.4.0 (2026-12-29)

- New command `yii perfbase:show` prints what a trace holds without sending it.
- Requires `perfbase/php-sdk` 1.11 and follows its default flags: the list of running programs is no longer captured unless you add `TrackProcessList`, and the new flag `TrackHost` (a description of the server) is on.
- Traces can be kept and sent in bulk: set `sending.mode` to `database` or `file`. `sync` stays the default and works as before.
- New commands `perfbase:sync` and `perfbase:clear`, and a migration for `yiisoft/db-migration`.
