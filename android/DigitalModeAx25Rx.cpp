#include "DigitalModeAx25Rx.h"
#include <cmath>
#include <utility>

namespace LatryDigital {

namespace {

constexpr int SampleRate = 16000;
constexpr int BaudRate = 1200;
constexpr double Pi = 3.14159265358979323846;

bool readAddress(
    const std::vector<uint8_t>& frame,
    size_t offset,
    Ax25Address& a)
{
    if (offset + 7 > frame.size())
        return false;

    bool padding = false;

    for (size_t i = 0; i < 6; ++i) {
        uint8_t raw = frame[offset + i];

        if (raw & 1)
            return false;

        char c = static_cast<char>(raw >> 1);

        if (c == ' ') {
            padding = true;
            continue;
        }

        if (padding ||
            !((c >= 'A' && c <= 'Z') ||
              (c >= '0' && c <= '9')))
            return false;

        a.callsign += c;
    }

    a.ssid = (frame[offset + 6] >> 1) & 15;
    return !a.callsign.empty();
}

bool validFcs(const std::vector<uint8_t>& frame)
{
    uint16_t crc = 0xffff;

    for (uint8_t b : frame) {
        crc ^= b;

        for (int i = 0; i < 8; ++i)
            crc = (crc >> 1) ^
                  ((crc & 1) ? 0x8408 : 0);
    }

    return crc == 0xf0b8;
}

}

Ax25Receiver::Filter::Filter(double frequency)
{
    for (int i = 0; i < Window; ++i) {
        const double phase =
            2 * Pi * frequency * i / SampleRate;

        cosine[i] = std::cos(phase);
        sine[i] = std::sin(phase);

        cc += cosine[i] * cosine[i];
        ss += sine[i] * sine[i];
        cs += cosine[i] * sine[i];
    }

    inverse = 1.0f / (cc * ss - cs * cs);
}

float Ax25Receiver::Filter::energy(
    const std::array<float, Window>& samples,
    size_t start) const
{
    float c = 0, s = 0;

    for (int i = 0; i < Window; ++i) {
        float v = samples[(start + i) % Window];

        c += v * cosine[i];
        s += v * sine[i];
    }

    return (ss*c*c - 2*cs*c*s + cc*s*s) * inverse;
}

Ax25Receiver::Ax25Receiver()
{
    reset();
}

void Ax25Receiver::reset()
{
    m_window.fill(0);
    m_pos = 0;
    m_samples = 0;
    m_lastFrameSample = 0;
    m_lastFrame.clear();

    for (int i = 0; i < Lanes; ++i) {
        auto& lane = m_lanes[i];
        lane = Lane{};

        lane.next = uint64_t(Window) * BaudRate
                    + i * SampleRate / Lanes;
    }
}

std::vector<Ax25ReceivedPacket> Ax25Receiver::feed(
    const float* pcm, size_t count)
{
    std::vector<Ax25ReceivedPacket> out;

    for (size_t i = 0; i < count; ++i) {
        m_window[m_pos] = pcm[i];
        m_pos = (m_pos + 1) % Window;
        ++m_samples;

        if (m_samples < Window)
            continue;

        const uint64_t tick = m_samples * BaudRate;

        const bool tone =
            m_mark.energy(m_window, m_pos) >=
            m_space.energy(m_window, m_pos);

        for (auto& lane : m_lanes) {
            if (tick < lane.next)
                continue;

            lane.next += SampleRate;

            if (lane.haveTone)
                receiveBit(lane,
                           lane.previousTone == tone,
                           out);

            lane.haveTone = true;
            lane.previousTone = tone;
        }
    }

    return out;
}

void Ax25Receiver::receiveBit(
    Lane& lane, bool bit,
    std::vector<Ax25ReceivedPacket>& out)
{
    lane.shift =
        (lane.shift >> 1) | (bit ? 0x80 : 0);

    if (lane.inFrame)
        lane.bits.push_back(bit ? 1 : 0);

    if (lane.shift == 0x7e) {
        if (lane.inFrame && lane.bits.size() > 8)
            finishFrame(
                lane.bits, lane.bits.size() - 8, out);

        lane.inFrame = true;
        lane.bits.clear();

    } else if (lane.shift == 0xff ||
               lane.bits.size() > 4096) {

        lane.inFrame = false;
        lane.bits.clear();
    }
}

void Ax25Receiver::finishFrame(
    const std::vector<uint8_t>& bits,
    size_t length,
    std::vector<Ax25ReceivedPacket>& out)
{
    std::vector<uint8_t> frame;

    uint8_t byte = 0;
    unsigned n = 0, ones = 0;

    for (size_t i = 0; i < length; ++i) {
        const bool bit = bits[i];

        if (bit) {
            if (++ones > 5)
                return;

            byte |= 1U << n;

        } else {
            if (ones == 5) {
                ones = 0;
                continue;
            }

            ones = 0;
        }

        if (++n == 8) {
            frame.push_back(byte);
            byte = 0;
            n = 0;
        }
    }

    if (n || frame.size() < 18 || !validFcs(frame))
        return;

    if (frame == m_lastFrame &&
        m_samples - m_lastFrameSample < 40)
        return;

    Ax25ReceivedPacket packet;

    if (!readAddress(frame, 0, packet.destination) ||
        (frame[6] & 1) ||
        !readAddress(frame, 7, packet.source))
        return;

    size_t offset = 14;
    bool last = frame[13] & 1;

    while (!last) {
        if (packet.digipeaters.size() >= 8 ||
            offset + 7 + 4 > frame.size())
            return;

        Ax25Address digi;

        if (!readAddress(frame, offset, digi))
            return;

        last = frame[offset + 6] & 1;

        packet.digipeaters.push_back(std::move(digi));
        offset += 7;
    }

    if (offset + 4 > frame.size() ||
        (frame[offset] & 0xef) != 0x03 ||
        frame[offset + 1] != 0xf0)
        return;

    packet.information.assign(
        frame.begin() + offset + 2,
        frame.end() - 2);

    m_lastFrame = frame;
    m_lastFrameSample = m_samples;

    out.push_back(std::move(packet));
}

}
