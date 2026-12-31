// 浏览器端二维码入口：只把生成器挂到 window，不依赖外部服务。
import qrcode from 'qrcode-generator';

window.DocQr = {
    makeSvg: function (text, cellSize, margin) {
        var qr = qrcode(0, 'M');
        qr.addData(String(text));
        qr.make();
        return qr.createSvgTag({
            cellSize: cellSize || 4,
            margin: typeof margin === 'number' ? margin : 8,
            scalable: true
        });
    }
};
