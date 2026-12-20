"""Run only with LibreOffice's own Python, using the disposable test export."""
from pathlib import Path
import secrets
import subprocess
import sys
import time

import uno
from com.sun.star.beans import PropertyValue


def options(**values):
    return tuple(PropertyValue(Name=k, Value=v) for k, v in values.items())


def edit(folder):
    # Isolate the profile, pipe, lock file and process from the user's desktop.
    pipe = 'pipe,name=ocnx' + secrets.token_hex(12) + ';urp;'
    program = Path(sys.executable).parent
    office = subprocess.Popen([program / 'soffice.com', '-env:UserInstallation=' + (folder / 'profile').as_uri(),
                               '--headless', '--norestore', '--nodefault', '--nofirststartwizard', '--accept=' + pipe],
                              creationflags=subprocess.CREATE_NO_WINDOW)
    desktop = book = None
    try:
        local = uno.getComponentContext()
        resolver = local.ServiceManager.createInstanceWithContext('com.sun.star.bridge.UnoUrlResolver', local)
        for _ in range(100):
            try:
                remote = resolver.resolve('uno:' + pipe + 'StarOffice.ComponentContext')
                break
            except Exception:
                if office.poll() is not None:
                    raise RuntimeError('Calc terminated')
                time.sleep(.2)
        else:
            raise RuntimeError('Cannot connect to the temporary Calc profile')
        desktop = remote.ServiceManager.createInstanceWithContext('com.sun.star.frame.Desktop', remote)
        book = desktop.loadComponentFromURL((folder / 'export.xlsx').as_uri(), '_blank', 0,
                                            options(Hidden=True, MacroExecutionMode=0, UpdateDocMode=0))
        sheet = book.Sheets.getByIndex(0)
        assert sheet.getCellRangeByName('B2').String == '000000123456789012345678'
        price = sheet.getCellRangeByName('C2')
        stock = sheet.getCellRangeByName('D2')
        assert price.Value == 10.1234 and stock.Value == 7
        price.Value = 19.9876
        stock.Value = 0
        book.storeAsURL((folder / 'edited.xlsx').as_uri(), options(FilterName='Calc MS Excel 2007 XML', Overwrite=True))
    finally:
        if book:
            book.close(True)
        if desktop:
            desktop.terminate()
        try:
            office.wait(timeout=10)
        except subprocess.TimeoutExpired:
            office.terminate()
            office.wait()


if __name__ == '__main__':
    edit(Path(sys.argv[1]).resolve())
