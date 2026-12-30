#include "ReflectorClient.h"
#include "DigitalModeSstv.h"

#include <QDateTime>
#include <QVariantMap>
#include <QImage>
#include <QDir>
#include <QFile>
#include <QTemporaryFile>
#include <QStandardPaths>

void ReflectorClient::onAx25PacketReceived(
    const QString& source,
    const QString& destination,
    const QStringList& digipeaters,
    const QByteArray& information)
{
    if (m_shutdownComplete)
        return;

    QVariantMap packet;

    packet["source"] = source;
    packet["destination"] = destination;
    packet["path"] = digipeaters.join(",");
    packet["message"] = QString::fromUtf8(information);
    packet["hex"] = QString::fromLatin1(information.toHex());
    packet["time"] =
        QDateTime::currentDateTime().toString("HH:mm:ss");
    packet["selectedTg"] = m_talkgroup;

    m_receivedAx25Packets.prepend(packet);

    while (m_receivedAx25Packets.size() > 100)
        m_receivedAx25Packets.removeLast();

    emit receivedAx25PacketsChanged();
}

void ReflectorClient::onRobot36ImageReceived(
    const QByteArray& rgb,
    int decodedLines,
    int synchronizedLines,
    int invalidPixels,
    int missingFrames)
{
    if (m_shutdownComplete)
        return;

    constexpr int W = LatryDigital::Robot36Width;
    constexpr int H = LatryDigital::Robot36Height;

    if (rgb.size() != W*H*3)
        return;

    const QImage image(
        reinterpret_cast<const uchar*>(rgb.constData()),
        W, H, W*3, QImage::Format_RGB888);

    const QString cachePath =
        QStandardPaths::writableLocation(
            QStandardPaths::CacheLocation);

    if (cachePath.isEmpty() || !QDir().mkpath(cachePath))
        return;

    QTemporaryFile file(
        QDir(cachePath).filePath("robot36-rx-XXXXXX.png"));

    if (!file.open() || !image.save(&file, "PNG") ||
        !file.flush())
        return;

    const QString newPath = file.fileName();

    file.setAutoRemove(false);
    file.close();

    if (m_receivedRobot36Image.isLocalFile())
        QFile::remove(m_receivedRobot36Image.toLocalFile());

    m_receivedRobot36Image = QUrl::fromLocalFile(newPath);

    m_receivedRobot36Info =
        tr("%1 | Lines %2/240 | Sync %3/240 | Missing %4 | Invalid %5")
            .arg(QDateTime::currentDateTime().toString("HH:mm:ss"))
            .arg(decodedLines)
            .arg(synchronizedLines)
            .arg(missingFrames)
            .arg(invalidPixels);

    emit receivedRobot36Changed();
}
