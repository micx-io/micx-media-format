ARG KICKSTART_IMAGE=ghcr.io/nfra-project/kickstart-flavor-php:unstable
FROM ${KICKSTART_IMAGE} AS imagemagick-build

ARG IMAGEMAGICK_VERSION=7.1.2-37
ARG IMAGEMAGICK_SHA256=c90991757eaff744e6a03be56a6ecbce5d72447f009b1e2e742edaabfab4137f
RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential ca-certificates curl pkg-config xz-utils \
    libbz2-dev libheif-dev libjpeg-dev liblcms2-dev liblzma-dev \
    libpng-dev libtiff-dev libwebp-dev zlib1g-dev
RUN set -eux; \
    curl -fsSL --retry 3 "https://github.com/ImageMagick/ImageMagick/releases/download/${IMAGEMAGICK_VERSION}/ImageMagick-${IMAGEMAGICK_VERSION}.tar.xz" -o /tmp/imagemagick.tar.xz; \
    printf '%s  %s\n' "$IMAGEMAGICK_SHA256" /tmp/imagemagick.tar.xz | sha256sum -c -; \
    mkdir /tmp/imagemagick-src; \
    tar -xJf /tmp/imagemagick.tar.xz --strip-components=1 -C /tmp/imagemagick-src; \
    cd /tmp/imagemagick-src; \
    ./configure --prefix=/usr/local/imagemagick --disable-shared --enable-static \
      --without-modules --without-magick-plus-plus --without-perl --without-x \
      --without-gslib --with-lcms --with-heic --with-jpeg --with-png --with-webp --with-tiff; \
    make -j"$(nproc)"; \
    make install

FROM ${KICKSTART_IMAGE}
ARG BUILD_DATE
LABEL org.opencontainers.image.created="${BUILD_DATE}"
ENV DEV_CONTAINER_NAME="micx-media-format"
COPY --from=imagemagick-build /usr/local/imagemagick/ /usr/local/imagemagick/
COPY container/ /opt/
COPY src/ /src/
RUN ["bash", "-c", "chown -R user /opt"]
RUN ["/kickstart/run/entrypoint.sh", "build"]
ENTRYPOINT ["/kickstart/run/entrypoint.sh", "standalone"]
