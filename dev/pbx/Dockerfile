# Test phone system for developing Open Queue Callback: Debian 12 + Asterisk (from source) + FreePBX 17.
# Not for production use. Build: docker build -t ocb-pbx dev/pbx
FROM debian:bookworm AS base
ENV DEBIAN_FRONTEND=noninteractive LANG=C.UTF-8

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates curl wget gnupg git sudo cron procps less nano net-tools iproute2 tcpdump sngrep \
    build-essential pkg-config autoconf automake libtool-bin bzip2 patch xz-utils unzip \
    apache2 mariadb-server mariadb-client \
    php8.2 php8.2-cli php8.2-common php8.2-curl php8.2-mysql php8.2-gd php8.2-mbstring php8.2-intl \
    php8.2-xml php8.2-bcmath php8.2-zip php8.2-ldap php8.2-soap php-pear libapache2-mod-php8.2 \
    nodejs npm sox mpg123 lame \
    libedit-dev libjansson-dev libxml2-dev libsqlite3-dev uuid-dev libssl-dev libsrtp2-dev \
    libncurses-dev libnewt-dev libcurl4-openssl-dev libspeex-dev libspeexdsp-dev libogg-dev \
    libvorbis-dev libical-dev libpopt-dev libxslt1-dev liburiparser-dev libunbound-dev \
    unixodbc unixodbc-dev odbc-mariadb python3 xmlstarlet \
 && rm -rf /var/lib/apt/lists/*

ARG AST=22
RUN cd /usr/src \
 && wget -q https://downloads.asterisk.org/pub/telephony/asterisk/asterisk-${AST}-current.tar.gz \
 && tar xzf asterisk-${AST}-current.tar.gz && rm asterisk-${AST}-current.tar.gz \
 && cd asterisk-${AST}.* \
 && ./configure --with-pjproject-bundled --with-jansson-bundled --libdir=/usr/lib > /tmp/ast-configure.log 2>&1 \
 && make menuselect.makeopts > /dev/null \
 && menuselect/menuselect --disable BUILD_NATIVE \
      --enable CORE-SOUNDS-EN-ULAW --enable CORE-SOUNDS-EN-WAV --enable EXTRA-SOUNDS-EN-ULAW \
      --enable MOH-OPSOUND-ULAW menuselect.makeopts \
 && make -j"$(nproc)" > /tmp/ast-make.log 2>&1 \
 && make install > /tmp/ast-install.log 2>&1 \
 && ldconfig \
 && cd /usr/src && rm -rf asterisk-${AST}.*

RUN groupadd -r asterisk && useradd -r -d /var/lib/asterisk -g asterisk asterisk \
 && usermod -aG audio,dialout asterisk \
 && mkdir -p /var/run/asterisk /etc/asterisk /var/lib/asterisk /var/log/asterisk /var/spool/asterisk \
 && chown -R asterisk:asterisk /var/run/asterisk /etc/asterisk /var/lib/asterisk /var/log/asterisk \
      /var/spool/asterisk /usr/lib/asterisk \
 && sed -i 's/^\(export APACHE_RUN_\(USER\|GROUP\)\)=.*/\1=asterisk/' /etc/apache2/envvars \
 && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && a2enmod rewrite > /dev/null && rm -f /var/www/html/index.html \
 && sed -i 's/^upload_max_filesize.*/upload_max_filesize = 120M/; s/^memory_limit.*/memory_limit = 256M/' \
      /etc/php/8.2/apache2/php.ini /etc/php/8.2/cli/php.ini

FROM base AS pbx
RUN cd /usr/src \
 && wget -q http://mirror.freepbx.org/modules/packages/freepbx/freepbx-17.0-latest.tgz \
 && tar xzf freepbx-17.0-latest.tgz && rm freepbx-17.0-latest.tgz && cd freepbx \
 && printf '[modules]\nautoload=yes\n' > /etc/asterisk/modules.conf && touch /etc/asterisk/cdr.conf \
 && chown asterisk:asterisk /etc/asterisk/*.conf \
 && service mariadb start && sleep 5 \
 && ./start_asterisk start && sleep 10 \
 && (./install -n || echo "install exit $?") \
 && for m in announcement callrecording timeconditions cel asteriskinfo manager queueprio miscdests; do \
      fwconsole ma downloadinstall $m || echo "could not add $m"; done \
 && fwconsole setting SIGNATURECHECK 0 \
 && (fwconsole chown; fwconsole reload; fwconsole ma list | grep -E 'queues|ivr|core ') \
 && fwconsole stop && sleep 3 && service mariadb stop

COPY start.sh /usr/local/bin/start.sh
RUN chmod +x /usr/local/bin/start.sh
EXPOSE 80
CMD ["/usr/local/bin/start.sh"]
