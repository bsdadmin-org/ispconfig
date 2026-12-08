PORTNAME=	ispconfig-installer
DISTVERSION=	3.3.3p2
DISTVERSIONSUFFIX=	-freebsd.3
PORTREVISION=	3
CATEGORIES=	sysutils www mail

MAINTAINER=	admin@bsdadmin.org
COMMENT=	Installs and updates the ISPConfig hosting control panel
WWW=		https://github.com/bsdadmin-org/ispconfig

LICENSE=	BSD3CLAUSE
LICENSE_FILE=	${WRKSRC}/LICENSE

ONLY_FOR_ARCHS=	amd64
ONLY_FOR_ARCHS_REASON=	the FreeBSD support of ISPConfig is tested on amd64 only

USE_GITHUB=	yes
GH_ACCOUNT=	bsdadmin-org
GH_PROJECT=	ispconfig

NO_ARCH=	yes
NO_BUILD=	yes

SUB_FILES=	ispconfig-installer pkg-message
SUB_LIST=	VERSION=${PKGVERSION}

PLIST_FILES=	sbin/ispconfig-installer

do-install:
	${INSTALL_SCRIPT} ${WRKDIR}/ispconfig-installer ${STAGEDIR}${PREFIX}/sbin
	@${MKDIR} ${STAGEDIR}${DATADIR}/ispconfig
# the tree as it is (modes and symlinks); the installer copies it and sets the permissions
	${CP} -Rp ${WRKSRC}/ ${STAGEDIR}${DATADIR}/ispconfig/

post-install:
	@(cd ${STAGEDIR}${PREFIX} && ${FIND} share/${PORTNAME} \( -type f -o -type l \) | ${SORT}) >> ${TMPPLIST}

.include <bsd.port.mk>
