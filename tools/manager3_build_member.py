"""Read one bounded CMS member from an already digest-checked Actions ZIP."""
from io import BytesIO
from stat import S_IFMT, S_IFREG
import sys
import zipfile


def member(blob, limit):
    if not 0 < len(blob) <= limit:
        raise ValueError()
    with zipfile.ZipFile(BytesIO(blob)) as archive:
        entry, = archive.infolist()
        if (entry.orig_filename != 'manager3-ui.p7m' or entry.header_offset != 0
                or S_IFMT(entry.external_attr >> 16) not in (0, S_IFREG)
                or entry.flag_bits & 1 or entry.compress_type not in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED)
                or not 0 < entry.file_size <= limit or not 0 < entry.compress_size <= limit):
            raise ValueError()
        # No extraction, path creation, or sender-provided output name.
        data = archive.read(entry)
        if len(data) != entry.file_size:
            raise ValueError()
        return data


if __name__ == '__main__':
    try:
        cap = int(sys.argv[1])
        sys.stdout.buffer.write(member(sys.stdin.buffer.read(cap + 1), cap))
    except Exception:
        sys.exit('invalid Manager3 archive')
