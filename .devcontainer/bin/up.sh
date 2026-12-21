#!/bin/bash
#
# Docker動作確認用: コンテナを作成して起動する
#

docker compose --file $(dirname "$0")/../compose.yaml up -d
