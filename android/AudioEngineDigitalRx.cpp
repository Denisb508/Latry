#include "AudioEngine.h"

void AudioEngine::resetDigitalRx()
{
    m_ax25Receiver.reset();
}

void AudioEngine::processDigitalRx(
    const float* samples, int count)
{
    if (!samples || count <= 0)
        return;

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
