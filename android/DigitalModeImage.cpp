#include "DigitalModeImage.h"

#include <QBuffer>
#include <QFile>
#include <QImage>
#include <QImageReader>
#include <QPainter>

namespace LatryDigital {

QByteArray loadRobot36Rgb(const QUrl& url, QString* error)
{
    auto fail = [&](const QString& message) -> QByteArray {
        if (error)
            *error = message;
        return {};
    };

    QString path;

    if (url.isLocalFile())
        path = url.toLocalFile();
    else if (url.scheme() == QStringLiteral("content"))
        path = url.toString(QUrl::FullyEncoded);
    else
        return fail(QStringLiteral("Unsupported image URL"));

    QFile file(path);

    if (!file.open(QIODevice::ReadOnly))
        return fail(file.errorString());

    constexpr qsizetype MaxFileSize = 32 * 1024 * 1024;

    QByteArray data;

    for (;;) {
        const QByteArray chunk = file.read(65536);

        if (chunk.isEmpty())
            break;

        if (data.size() + chunk.size() > MaxFileSize)
            return fail(QStringLiteral("Image file exceeds 32 MB"));

        data.append(chunk);
    }

    if (file.error() != QFileDevice::NoError)
        return fail(file.errorString());

    QBuffer buffer(&data);
    buffer.open(QIODevice::ReadOnly);

    QImageReader reader(&buffer);
    reader.setAutoTransform(true);
    reader.setDecideFormatFromContent(true);

    const QSize size = reader.size();

    if (!size.isValid() ||
        qint64(size.width()) * size.height() > 32000000)
        return fail(QStringLiteral("Invalid or oversized image"));

    if (size.width() > 640 || size.height() > 640)
        reader.setScaledSize(
            size.scaled(640, 640, Qt::KeepAspectRatio));

    QImage image = reader.read();

    if (image.isNull())
        return fail(reader.errorString());

    image = image.scaled(
        320, 240,
        Qt::KeepAspectRatio,
        Qt::SmoothTransformation);

    QImage canvas(320, 240, QImage::Format_RGB32);
    canvas.fill(Qt::black);

    {
        QPainter painter(&canvas);
        painter.drawImage(
            (320 - image.width()) / 2,
            (240 - image.height()) / 2,
            image);
    }

    canvas = canvas.convertToFormat(QImage::Format_RGB888);

    QByteArray rgb;
    rgb.reserve(320 * 240 * 3);

    for (int y = 0; y < 240; ++y)
        rgb.append(
            reinterpret_cast<const char*>(canvas.constScanLine(y)),
            320 * 3);

    return rgb;
}

}
