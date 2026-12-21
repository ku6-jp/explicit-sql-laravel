FROM php:8.6-fpm-trixie

# ビルド時の引数としてホスト機を使うユーザーのUIDとGIDを取得する
ARG IDE_UID
ARG IDE_GID

# devcontainerの一般的な慣習として、ソースツリーは/workspaces/<project>に置くためそれに習う
# /workspaces/<project>に直接マウント出来るため、/workspacesは必須ではないのだが
# 意味的には実体ディレクトリが有った方が良いと思われるので作っておく
RUN mkdir /workspaces

# IDEが接続時に使用するユーザーを作成する
# このユーザーは、引数として与えられたホスト機における利用者のUIDとGIDを使用する
# こうすることで、マウントしたディレクトリ内での操作時に、同じユーザーが操作することになる
RUN groupadd -g $IDE_GID ide
RUN adduser --uid $IDE_UID --ingroup ide ide

# Microsoft ODBC Driver for SQL Server(pdo_sqlsrv が通信に使う)のためにMicrosoftのレポジトリをインストールする
RUN curl -fsSL -o /tmp/packages-microsoft-prod.deb https://packages.microsoft.com/config/debian/13/packages-microsoft-prod.deb \
    && dpkg -i /tmp/packages-microsoft-prod.deb \
    && rm /tmp/packages-microsoft-prod.deb

# 必要なソフトをインストール
# - 7zip: Composerが解凍に使う用
# - unzip: PIEが使う
# - git, ca-certificates, curl: Claude Codeインストール用
# - postgresql-client: コンソールからPostgreSQLに接続するため
# - mariadb-client-compat: コンソールからMariaDB, MySQLに接続するため
# - libtool: PIEが使う
# - libzip-dev: PHPのzip extension用
# - libpq-dev: PHPのPostgreSQL接続用
# - libonig-dev: PHPのmbstring extension用
# - unixodbc-dev: PIEでSQLServer接続をビルドするために参照する(sql.h)
# - msodbcsql18: SQLServer接続に必要
RUN apt update && apt install -y \
    7zip \
    unzip \
    git \
    ca-certificates \
    curl \
    postgresql-client \
    mariadb-client-compat \
    libtool \
    libzip-dev \
    libpq-dev \
    libonig-dev \
    unixodbc-dev \
    && ACCEPT_EULA=Y apt install -y msodbcsql18 \
    && rm -rf /var/lib/apt/lists/*

# 必要なPHP拡張をインストール
# - mbstring: Laravel が必要とする
# - bcmath: DECIMAL を BcMath\Number で扱う機能のテスト用
# - pdo, pdo_*: 各種データベース接続のため
RUN docker-php-ext-install \
    zip \
    mbstring \
    bcmath \
    pdo \
    pdo_pgsql \
    pdo_mysql

# PIEをインストール
RUN curl -fsSL https://github.com/php/pie/releases/latest/download/pie.phar -o /usr/local/bin/pie && chmod +x /usr/local/bin/pie

# SQLServer接続をインストール
RUN pie install --no-cache microsoft/sqlsrv microsoft/pdo_sqlsrv

# composer install
COPY --from=composer /usr/bin/composer /usr/bin/composer

# ideユーザーに変更してホームディレクトリに移動
USER ide
WORKDIR /home/ide

# .claude.jsonを.claudeディレクトリに含めるために指定する(.claudeディレクトリ自体はデフォルトと同じ)
ENV CLAUDE_CONFIG_DIR=/home/ide/.claude

# ideユーザーにClaude Code のネイティブインストール
RUN curl -fsSL https://claude.ai/install.sh | bash

# PATHに$HOME/.local/binを追加
RUN echo 'export PATH="$HOME/.local/bin:$PATH"' >> .bashrc

# 一応rootに戻しておく
USER root

