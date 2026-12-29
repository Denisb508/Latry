#pragma once

#include <cstddef>
#include <cstdint>
#include <memory>
#include <vector>

namespace LatryDigital {

enum class Mode {
    Ax25,
    Robot36
};

class DigitalModeTxSource {
public:
    DigitalModeTxSource(Mode mode, std::vector<float> pcm);
    ~DigitalModeTxSource();

    DigitalModeTxSource(const DigitalModeTxSource&) = delete;
    DigitalModeTxSource& operator=(const DigitalModeTxSource&) = delete;

    std::vector<uint8_t> nextFrame();

    bool finished() const;
    size_t totalFrames() const;
    size_t sentFrames() const;

private:
    struct Impl;
    std::unique_ptr<Impl> impl;
};

}
