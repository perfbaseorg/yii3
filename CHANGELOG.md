# Changelog

All notable changes to `perfbase/yii3` will be documented in this file.

## Unreleased

- Traces can be kept and sent in bulk: set `sending.mode` to `database` or `file`. `sync` stays the default and works as before.
- New commands `perfbase:sync` and `perfbase:clear`, and a migration for `yiisoft/db-migration`.
