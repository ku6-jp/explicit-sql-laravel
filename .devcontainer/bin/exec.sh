#!/bin/bash
#
# Docker動作確認用: devcontainerにシェルで入る
#

docker exec -w /workspaces/explicit-sql -i -t --user ide explicit-sql-laravel-devcontainer /bin/bash
