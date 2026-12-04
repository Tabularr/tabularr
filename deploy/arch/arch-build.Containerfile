# The image deploy/arch/build-arch.sh runs makepkg in.
#
# makepkg needs an Arch userland, and the Debian build rig has none. base-devel carries
# makepkg, fakeroot and pacman. The image is pinned by digest under its dated tag, so every
# build uses the same makepkg even if the tag is pushed again, and nothing here runs
# pacman -Syu, which would make the image whatever Arch was on the day it was built. namcap is run on the arch-tpl lab guest instead, where the rolling release is
# the thing under test.
FROM docker.io/archlinux/archlinux:base-devel-20261101.0.620341@sha256:f4b1552efe1c7650b951540a6db913c9bd7bbee89c464b570e4835c6c7bb1309

# makepkg refuses to run as root. The builder's own makepkg.conf sets the compression Arch's
# own packages are built with. makepkg.conf's default zstd level made the package 77 MB on
# build 9386, against 47 MB for the .deb of the same payload.
RUN useradd --create-home builder \
    && install -d -o builder -g builder /home/builder/.config/pacman \
    && printf '%s\n' 'COMPRESSZST=(zstd -c -T0 --ultra -20 -)' > /home/builder/.config/pacman/makepkg.conf
