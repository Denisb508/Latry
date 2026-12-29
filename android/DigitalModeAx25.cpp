#include "DigitalModeAx25.h"

#include <cmath>
#include <stdexcept>

namespace LatryDigital {

namespace {

constexpr int SampleRate = 16000;
constexpr int BaudRate = 1200;
constexpr double Pi = 3.14159265358979323846;

void appendAddress(std::vector<uint8_t>& frame,
                   const Ax25Address& address,
                   bool last, bool command)
{
    if (address.callsign.empty() ||
        address.callsign.size() > 6 ||
        address.ssid > 15)
        throw std::invalid_argument("Invalid AX.25 address");

    for (char ch : address.callsign) {
        if (!((ch >= 'A' && ch <= 'Z') ||
              (ch >= '0' && ch <= '9')))
            throw std::invalid_argument("Invalid AX.25 callsign");
    }

    for (size_t i = 0; i < 6; ++i) {
        uint8_t ch = i < address.callsign.size()
            ? address.callsign[i] : ' ';
        frame.push_back(ch << 1);
    }

    frame.push_back(0x60 |
                    (address.ssid << 1) |
                    (last ? 1 : 0) |
                    (command ? 0x80 : 0));
}

uint16_t crc16(const std::vector<uint8_t>& frame)
{
    uint16_t crc = 0xffff;

    for (uint8_t byte : frame) {
        crc ^= byte;

        for (int i = 0; i < 8; ++i)
            crc = (crc >> 1) ^
                  ((crc & 1) ? 0x8408 : 0);
    }

    return static_cast<uint16_t>(~crc);
}

}

std::vector<float> encodeAx25Afsk1200(
    const Ax25Address& source,
    const Ax25Address& destination,
    std::string_view information)
{
    if (information.size() > 256)
        throw std::invalid_argument("AX.25 information too long");

    std::vector<uint8_t> frame;

    appendAddress(frame, destination, false, true);
    appendAddress(frame, source, true, false);

    frame.push_back(0x03);
    frame.push_back(0xf0);

    for (unsigned char ch : information)
        frame.push_back(ch);

    const uint16_t fcs = crc16(frame);

    frame.push_back(fcs & 0xff);
    frame.push_back(fcs >> 8);

    std::vector<float> pcm;

    bool mark = true;
    double phase = 0.0;
    uint64_t bitCount = 0;

    auto emitBit = [&](bool bit) {
        if (!bit)
            mark = !mark;

        ++bitCount;

        const uint64_t target =
            (bitCount * SampleRate + BaudRate / 2) / BaudRate;

        const double frequency = mark ? 1200.0 : 2200.0;
        const double step = 2.0 * Pi * frequency / SampleRate;

        while (pcm.size() < target) {
            pcm.push_back(static_cast<float>(0.4 * std::sin(phase)));

            phase += step;

            if (phase >= 2.0 * Pi)
                phase -= 2.0 * Pi;
        }
    };

    auto flag = [&]() {
        for (int b = 0; b < 8; ++b)
            emitBit((0x7e >> b) & 1);
    };

    for (int i = 0; i < 45; ++i)
        flag();

    int ones = 0;

    for (uint8_t byte : frame) {
        for (int b = 0; b < 8; ++b) {
            const bool bit = (byte >> b) & 1;

            emitBit(bit);

            if (bit) {
                if (++ones == 5) {
                    emitBit(false);
                    ones = 0;
                }
            } else {
                ones = 0;
            }
        }
    }

    for (int i = 0; i < 5; ++i)
        flag();

    return pcm;
}

}
