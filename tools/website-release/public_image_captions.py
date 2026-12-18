"""Derive the exact public image caption release from an authenticated main push."""
import subprocess
import sys
import tarfile

import image_help
import install


if __name__ == '__main__':
    try:
        image_help.main(install.CAPTIONS_SCOPE, 'public_image_captions.py', 'public-image-captions')
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError, tarfile.TarError) as exc:
        sys.exit(f'Public image caption preparation refused: {exc}')
