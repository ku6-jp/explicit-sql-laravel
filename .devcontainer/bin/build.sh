#!/bin/bash
#
# Docker動作確認用: imageをビルドする
#

COMPOSE_DIR=$(dirname "$0")/..

if [ ! -e $COMPOSE_DIR/.env ]; then
  echo IDE_UID=$(id -u) > $COMPOSE_DIR/.env
  echo IDE_GID=$(id -g) >> $COMPOSE_DIR/.env
fi

docker compose --file $COMPOSE_DIR/compose.yaml build --no-cache
