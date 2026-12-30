#include "AudioEngine.h"
#include "DigitalModeSstvRx.h"
#include <utility>

namespace {
constexpr size_t MaxSstvRxSamples =
    AudioEngine::SAMPLE_RATE * 60;
}

void AudioEngine::resetDigitalRx()
{
    m_ax25Receiver.reset();
    m_sstvRxPcm.clear();
    m_sstvRxOverflow = false;
    m_sstvRxMissingFrames = 0;
}

void AudioEngine::processDigitalRx(
    const float* samples, int count)
{
    if (!samples || count <= 0)
        return;

    if (!m_sstvRxOverflow) {
        if (m_sstvRxPcm.size() + static_cast<size_t>(count)
                <= MaxSstvRxSamples) {
            m_sstvRxPcm.insert(
                m_sstvRxPcm.end(), samples, samples + count);
        } else {
            m_sstvRxPcm.clear();
            m_sstvRxOverflow = true;
        }
    }

    auto formatAddress = [](const LatryDigital::Ax25Address& a) {
        QString call = QString::fromStdString(a.callsign);

        if (a.ssid)
            call += QStringLiteral("-") + QString::number(a.ssid);

        return call;
    };

    for (const auto& packet :
         m_ax25Receiver.feed(samples, static_cast<size_t>(count))) {

        QStringList path;

        for (const auto& digi : packet.digipeaters)
            path.append(formatAddress(digi));

        emit ax25PacketReceived(
            formatAddress(packet.source),
            formatAddress(packet.destination),
            path,
            QByteArray(
                packet.information.data(),
                static_cast<qsizetype>(packet.information.size())));
    }
}


void AudioEngine::digitalRxGap(
    unsigned frames, int samplesPerFrame)
{
    m_ax25Receiver.reset();

    if (m_sstvRxOverflow || m_sstvRxPcm.empty())
        return;

    const size_t missing =
        static_cast<size_t>(frames) * samplesPerFrame;

    if (missing > MaxSstvRxSamples - m_sstvRxPcm.size()) {
        m_sstvRxPcm.clear();
        m_sstvRxOverflow = true;
        return;
    }

    m_sstvRxPcm.insert(m_sstvRxPcm.end(), missing, 0.0f);
    m_sstvRxMissingFrames += static_cast<int>(frames);
}

void AudioEngine::finishDigitalRx()
{
    auto pcm = std::move(m_sstvRxPcm);

    const int missing = m_sstvRxMissingFrames;
    const bool overflow = m_sstvRxOverflow;

    resetDigitalRx();

    if (overflow || pcm.size() < SAMPLE_RATE)
        return;

    auto image = LatryDigital::decodeRobot36(pcm);

    if (!image || image->decodedLines == 0)
        return;

    emit robot36ImageReceived(
        QByteArray(
            reinterpret_cast<const char*>(image->rgb.data()),
            static_cast<qsizetype>(image->rgb.size())),
        image->decodedLines,
        image->synchronizedLines,
        image->invalidPixels,
        missing);
}
