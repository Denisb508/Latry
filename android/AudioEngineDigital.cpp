#include "AudioEngine.h"

#include <QDebug>
#include <QTimer>
#include <exception>
#include <utility>

bool AudioEngine::startDigitalTx(
    LatryDigital::Mode mode,
    std::vector<float> pcm)
{
    if (!m_audioReady || m_recording || m_digitalTx)
        return false;

    try {
        m_digitalTx =
            std::make_unique<LatryDigital::DigitalModeTxSource>(
                mode, std::move(pcm));

        if (!m_digitalTxTimer) {
            m_digitalTxTimer = new QTimer(this);
            m_digitalTxTimer->setTimerType(Qt::PreciseTimer);
            m_digitalTxTimer->setInterval(FRAME_SIZE_MS);

            connect(m_digitalTxTimer, &QTimer::timeout,
                    this, &AudioEngine::advanceDigitalTx);
        }

        m_digitalTxTimer->start();

        qInfo() << "Digital TX started:"
                << m_digitalTx->totalFrames() << "frames";

        return true;

    } catch (const std::exception& e) {
        resetDigitalTx();
        qWarning() << "Digital TX start failed:" << e.what();
        return false;
    }
}

void AudioEngine::advanceDigitalTx()
{
    if (!m_digitalTx)
        return;

    try {
        auto packet = m_digitalTx->nextFrame();
        const bool completed = m_digitalTx->finished();

        if (!packet.empty()) {
            emit audioDataEncoded(QByteArray(
                reinterpret_cast<const char*>(packet.data()),
                packet.size()));
        }

        if (completed && m_digitalTx) {
            resetDigitalTx();
            emit digitalTxFinished(true);
        }

    } catch (const std::exception& e) {
        qWarning() << "Digital TX error:" << e.what();
        abortDigitalTx();
    }
}

void AudioEngine::resetDigitalTx()
{
    if (m_digitalTxTimer)
        m_digitalTxTimer->stop();

    m_digitalTx.reset();
}

void AudioEngine::abortDigitalTx()
{
    if (!m_digitalTx)
        return;

    resetDigitalTx();
    emit digitalTxFinished(false);
}
