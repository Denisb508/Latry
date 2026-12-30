#pragma once

#include "DigitalModeAx25.h"
#include <array>
#include <cstddef>
#include <cstdint>
#include <vector>

namespace LatryDigital {

struct Ax25ReceivedPacket {
    Ax25Address source;
    Ax25Address destination;
    std::vector<Ax25Address> digipeaters;
    std::string information;
};

class Ax25Receiver {
public:
    Ax25Receiver();
    void reset();

    std::vector<Ax25ReceivedPacket>
    feed(const float* pcm, size_t count);

private:
    static constexpr int Window = 13;
    static constexpr int Lanes = 16;

    struct Filter {
        std::array<float, Window> cosine{}, sine{};
        float cc = 0, ss = 0, cs = 0, inverse = 0;

        explicit Filter(double frequency);

        float energy(
            const std::array<float, Window>& samples,
            size_t start) const;
    };

    struct Lane {
        uint64_t next = 0;
        uint8_t shift = 0;
        bool haveTone = false;
        bool previousTone = false;
        bool inFrame = false;
        std::vector<uint8_t> bits;
    };

    void receiveBit(
        Lane& lane, bool bit,
        std::vector<Ax25ReceivedPacket>& out);

    void finishFrame(
        const std::vector<uint8_t>& bits,
        size_t length,
        std::vector<Ax25ReceivedPacket>& out);

    Filter m_mark{1200.0}, m_space{2200.0};
    std::array<float, Window> m_window{};
    std::array<Lane, Lanes> m_lanes{};

    size_t m_pos = 0;
    uint64_t m_samples = 0;
    uint64_t m_lastFrameSample = 0;

    std::vector<uint8_t> m_lastFrame;
};

}
