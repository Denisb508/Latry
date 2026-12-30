#include "ReflectorClient.h"
#include "DigitalModeAx25.h"
#include "DigitalModeSstv.h"
#include "DigitalModeImage.h"

#include <QDebug>
#include <QMetaObject>
#include <QThread>
#include <exception>
#include <utility>

bool ReflectorClient::canStartDigitalTransmission() const
{
    return !m_pagerOnlyMode &&
           !m_shutdownComplete &&
           m_state == Connected &&
           m_audioReady &&
           m_audioEngine &&
           m_talkgroup != 0 &&
           !m_pttActive &&
           !m_digitalTxActive &&
           !m_txStopPending &&
           !m_pttReleasePending &&
           !m_pttPermissionRestartPending &&
           !m_isReceivingAudio &&
           m_currentTalker.isEmpty() &&
           m_tcpSocket &&
           m_tcpSocket->state() == QAbstractSocket::ConnectedState &&
           m_udpSocket &&
           m_udpSocket->state() == QAbstractSocket::BoundState;
}

bool ReflectorClient::startDigitalTransmission(
    LatryDigital::Mode mode,
    std::vector<float> pcm)
{
    if (!canStartDigitalTransmission())
        return false;

    const qint64 durationMs =
        ((pcm.size() + 8000 + 319) / 320) * 20;

    if (m_txTimeoutEnabled &&
        durationMs + 1000 >= qint64(m_txTimeoutSeconds) * 1000) {
        qWarning() << "Digital TX exceeds configured TX timeout";
        return false;
    }

    bool started = false;

    auto startAudio = [&]() {
        started = m_audioEngine->startDigitalTx(
            mode, std::move(pcm));
    };

    if (m_audioEngine->thread() == QThread::currentThread()) {
        startAudio();
    } else {
        if (!m_audioEngine->thread()->isRunning())
            return false;

        if (!QMetaObject::invokeMethod(
                m_audioEngine, startAudio,
                Qt::BlockingQueuedConnection))
            return false;
    }

    if (!started)
        return false;

    m_digitalTxActive = true;
    m_digitalTxSucceeded = false;
    m_pttActive = true;

    m_usePriorityMode = false;
    resetTalkgroupSelectionTimer();

    m_txTimeoutWarningFeedbackSent = false;

    if (m_txTimer) {
        m_txSeconds = 0;
        m_txTimer->start();
        emit txTimeStringChanged();
    }

#if defined(Q_OS_ANDROID)
    m_resumeAndroidPttAfterReconnect = false;
    updateServiceTransmitState(true);
#endif

    updateTxTimeoutWarningState();

    emit digitalTxActiveChanged();
    emit pttActiveChanged();

    qInfo() << "Digital PTT started on TG" << m_talkgroup;

    return true;
}

bool ReflectorClient::sendAx25Packet(
    const QString& source, int sourceSsid,
    const QString& destination, int destinationSsid,
    const QString& information)
{
    if (!canStartDigitalTransmission() ||
        sourceSsid < 0 || sourceSsid > 15 ||
        destinationSsid < 0 || destinationSsid > 15)
        return false;

    try {
        auto pcm = LatryDigital::encodeAx25Afsk1200(
            {source.trimmed().toUpper().toLatin1().toStdString(),
             static_cast<uint8_t>(sourceSsid)},
            {destination.trimmed().toUpper().toLatin1().toStdString(),
             static_cast<uint8_t>(destinationSsid)},
            information.toUtf8().toStdString());

        return startDigitalTransmission(
            LatryDigital::Mode::Ax25, std::move(pcm));

    } catch (const std::exception& e) {
        qWarning() << "AX25 TX rejected:" << e.what();
        return false;
    }
}

bool ReflectorClient::sendRobot36(const QByteArray& rgb)
{
    if (!canStartDigitalTransmission() || rgb.size() != 320*240*3)
        return false;

    try {
        const auto* begin =
            reinterpret_cast<const uint8_t*>(rgb.constData());

        std::vector<uint8_t> pixels(begin, begin + rgb.size());

        return startDigitalTransmission(
            LatryDigital::Mode::Robot36,
            LatryDigital::encodeRobot36(pixels));

    } catch (const std::exception& e) {
        qWarning() << "Robot36 TX rejected:" << e.what();
        return false;
    }
}

void ReflectorClient::onDigitalTxFinished(bool success)
{
    if (!m_digitalTxActive || !m_pttActive || m_txStopPending)
        return;

    m_digitalTxSucceeded = success;
    m_txStopPending = true;

    onTxDrainComplete();
}

void ReflectorClient::finishDigitalTxState(bool success)
{
    if (!m_digitalTxActive)
        return;

    m_digitalTxActive = false;
    m_digitalTxSucceeded = false;

    emit digitalTxActiveChanged();
    emit digitalTxCompleted(success);
}

bool ReflectorClient::sendRobot36Image(const QUrl& imageUrl)
{
    if (!canStartDigitalTransmission())
        return false;

    QString error;
    const QByteArray rgb =
        LatryDigital::loadRobot36Rgb(imageUrl, &error);

    if (rgb.isEmpty()) {
        qWarning() << "SSTV image rejected:" << error;
        return false;
    }

    return sendRobot36(rgb);
}
