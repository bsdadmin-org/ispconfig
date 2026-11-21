#!/usr/bin/env bash

PATH=/sbin:/usr/sbin:/bin:/usr/bin:/usr/local/sbin:/usr/local/bin:/usr/X11R6/bin

_UPD=1

# padding handles script being overwritten during updates
# see https://git.ispconfig.org/ispconfig/ispconfig3/issues/4227

##################################################
##################################################
##################################################
##################################################
##################################################
##################################################
##################################################
##################################################
##################################################
##################################################
##################################################
##################################################

SOURCE=$1
AUTOINSTALL_ARG=""
URL=""

# Parse additional arguments
shift
while [[ $# -gt 0 ]]; do
	case $1 in
		--autoinstall*)
			AUTOINSTALL_ARG="$1"
			shift
			;;
		*)
			shift
			;;
	esac
done

if [[ "$SOURCE" == "stable" ]] ; then
	URL="https://www.ispconfig.org/downloads/ISPConfig-3-stable.tar.gz"
elif [[ "$SOURCE" == "nightly" ]] ; then
	URL="https://www.ispconfig.org/downloads/ISPConfig-3-nightly.tar.gz"
elif [[ "$SOURCE" == "git-develop" ]] ; then
	URL="https://git.ispconfig.org/ispconfig/ispconfig3/-/archive/develop/ispconfig3-develop.tar.gz"
elif [[ "$SOURCE" == git:* ]] ; then
	BRANCH="${SOURCE#git:}"
	URL="https://git.ispconfig.org/ispconfig/ispconfig3/-/archive/${BRANCH}/ispconfig3-${BRANCH}.tar.gz?ref_type=heads"
else 
	echo "Please choose an installation source (stable, nightly, git-develop)"
	exit 1
fi

CURDIR=$PWD

cd /tmp

{
if [ -n "${_UPD}" ]
then
    {
        save_umask=`umask`
        umask 0077 \
        && tmpdir=`mktemp -dt "$(basename $0).XXXXXXXXXX"` \
        && test -d "${tmpdir}" \
        && cd "${tmpdir}"
        umask $save_umask
    } || {
        echo 'mktemp failed'
        exit 1
    }

    echo "Downloading ISPConfig update."
    if command -v wget >/dev/null 2>&1; then
        wget -q -O ISPConfig-3.tar.gz "${URL}"
    else
        # FreeBSD base has fetch(1)
        fetch -q -o ISPConfig-3.tar.gz "${URL}"
    fi
    if [ -f ISPConfig-3.tar.gz ]
    then
        echo "Unpacking ISPConfig update."
        tar xzf ISPConfig-3.tar.gz --strip-components=1
        if [ "$(uname -s)" = "FreeBSD" ] && [ ! -f install/dist/lib/freebsd.lib.php ]; then
            echo "This ISPConfig release has no FreeBSD support. Update from a source tree with the FreeBSD patches"
            echo "instead: cd <source>/install && php -q update.php"
            cd /tmp
            rm -rf "${tmpdir}"
            cd "$CURDIR"
            exit 1
        fi
        cd install/
        php -q \
            -d disable_classes= \
            -d disable_functions= \
            -d open_basedir= \
            update.php ${AUTOINSTALL_ARG}
        cd /tmp
        rm -rf "${tmpdir}"
    else
        echo "Unable to download the update."
		cd "$CURDIR"
        exit 1
    fi

fi

cd "$CURDIR"
exit 0
}
